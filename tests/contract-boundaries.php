<?php

declare(strict_types=1);

namespace Componenta\Retry\Tests;

use Componenta\Backoff\{ExponentialBackoff, FullJitter, JitteredBackoff};
use Componenta\Retry\{CallbackCondition, NativeSleeper, RetryAttempt, RetryExecutor, RetryOnException, RetryPolicy, StopReason};
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

function retryFirstAttempt(RetryAttempt $attempt): bool
{
    return $attempt->attemptNumber === 1;
}

/** @return array<string, \Closure(): void> */
function boundaryCases(): array
{
    return [
        'callable forms preserve bindings and support reference parameters' => static function (): void {
            $time = new FakeTime(); $calls = 0;
            $callbacks = new class {
                public array $events = [];
                public function __invoke(): int { return 7; }
                public function classify(RetryAttempt &$attempt): bool {
                    $number = $attempt->attemptNumber;
                    $attempt = RetryAttempt::returned(99, 0, null);
                    return $number === 1;
                }
                public function floor(RetryAttempt &$attempt): int {
                    $this->events[] = ['floor', $attempt->attemptNumber];
                    $attempt = RetryAttempt::returned(99, 0, null);
                    return 4;
                }
                public function wait(RetryAttempt &$attempt, int &$delay): void {
                    $this->events[] = ['wait', $attempt->attemptNumber, $delay];
                    $delay = 0;
                }
                public static function staticFloor(RetryAttempt $attempt): int { return 3; }
            };
            $predicate = new CallbackCondition([$callbacks, 'classify']);
            $policy = new RetryPolicy(3, new Backoff(1), $predicate, 10, [$callbacks, 'floor']);
            $executor = new RetryExecutor($time, $time);
            $report = $executor->run($callbacks, $policy, [$callbacks, 'wait']);
            same(7, $report->unwrap()); same(2, $report->lastAttempt->attemptNumber);
            same(StopReason::ConditionDeclined, $report->reason);
            same([4], $time->sleeps); same([['floor', 1], ['wait', 1, 4]], $callbacks->events);
            $policy = new RetryPolicy(2, new Backoff(1), new CallbackCondition(__NAMESPACE__ . '\\retryFirstAttempt'),
                10, [$callbacks::class, 'staticFloor']);
            $report = $executor->run(static function () use (&$calls): int { return ++$calls; }, $policy);
            same(2, $report->unwrap()); same([4, 3], $time->sleeps);
            same(StopReason::ConditionDeclined, $report->reason);
        },
        'every configured exception type is validated eagerly' => static function (): void {
            foreach ([\stdClass::class, 'Componenta\\Retry\\Tests\\MissingException'] as $invalid) {
                raises(InvalidArgumentException::class, static fn() => new RetryOnException(RuntimeException::class, $invalid));
                raises(InvalidArgumentException::class, static fn() => new RetryOnException(RuntimeException::class, \LogicException::class, $invalid));
            }
            $condition = new RetryOnException(RuntimeException::class, \LogicException::class);
            same(true, $condition->shouldRetry(RetryAttempt::thrown(1, 0, new InvalidArgumentException())));
            same(false, $condition->shouldRetry(RetryAttempt::returned(1, 0, new InvalidArgumentException())));
        },
        'negative integer domains reject values beyond the nearest boundary' => static function (): void {
            $condition = new CallbackCondition(static fn() => true);
            $backoff = new Backoff(0);
            foreach ([-1, -2, PHP_INT_MIN] as $negative) {
                raises(InvalidArgumentException::class, static fn() => new RetryPolicy($negative, $backoff, $condition));
                raises(InvalidArgumentException::class, static fn() => new RetryPolicy(1, $backoff, $condition, $negative));
                raises(InvalidArgumentException::class, static fn() => RetryAttempt::returned($negative, 0, null));
                raises(InvalidArgumentException::class, static fn() => RetryAttempt::returned(1, $negative, null));
                raises(InvalidArgumentException::class, static fn() => (new NativeSleeper())->sleep($negative));
                $time = new FakeTime(); $calls = 0;
                $operation = static function () use (&$calls): int { return ++$calls; };
                $executor = new RetryExecutor($time, $time);
                raises(UnexpectedValueException::class, static fn() => $executor->run($operation,
                    new RetryPolicy(2, new Backoff($negative), $condition)));
                same(1, $calls); same([], $time->sleeps);
                $time->now = $negative;
                raises(UnexpectedValueException::class, static fn() => $executor->run($operation,
                    new RetryPolicy(2, $backoff, $condition)));
                same(1, $calls); same([], $backoff->ordinals);
            }
        },
        'real exponential backoff and full jitter compose with the delay floor' => static function (): void {
            $time = new FakeTime(); $ranges = []; $draws = [0, 4, 10, 1]; $calls = 0;
            $backoff = new JitteredBackoff(new ExponentialBackoff(3, 10), new FullJitter(
                static function (int $min, int $max) use (&$ranges, &$draws): int {
                    $ranges[] = [$min, $max];
                    return array_shift($draws);
                }), 10);
            $policy = new RetryPolicy(5, $backoff, new CallbackCondition(static fn() => true), null, static fn() => 2);
            $report = (new RetryExecutor($time, $time))->run(static function () use (&$calls): int { return ++$calls; }, $policy);
            same([[0, 3], [0, 6], [0, 10], [0, 10]], $ranges); same([], $draws);
            same([2, 4, 10, 2], $time->sleeps); same(18, $report->elapsedMilliseconds);
            same(5, $report->unwrap()); same(StopReason::AttemptsExhausted, $report->reason);
        },
    ];
}
