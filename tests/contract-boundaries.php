<?php

declare(strict_types=1);

namespace Componenta\Retry\Tests;

use Componenta\Backoff\{ExponentialBackoff, FullJitter, JitteredBackoff};
use Componenta\Retry\{CallbackCondition, RetryAttempt, RetryExecutor, RetryOnException, RetryPolicy, StopReason};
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
                $failure = raises(InvalidArgumentException::class, static fn() => new RetryOnException(RuntimeException::class, $invalid));
                same('Expected a Throwable type: ' . $invalid, $failure->getMessage());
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
                $time = new FakeTime(); $calls = 0;
                $operation = static function () use (&$calls): int { return ++$calls; };
                $executor = new RetryExecutor($time, $time);
                raises(UnexpectedValueException::class, static fn() => $executor->run($operation,
                    new RetryPolicy(2, new Backoff($negative), $condition)));
                same(1, $calls); same([], $time->sleeps);
                $time->now = $negative;
                raises(RuntimeException::class, static fn() => $executor->run($operation,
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
        'default executor operates with real native dependencies' => static function (): void {
            $calls = 0;
            $report = (new RetryExecutor())->run(static function () use (&$calls): int { return ++$calls; },
                new RetryPolicy(2, new Backoff(1), new CallbackCondition(static function (RetryAttempt $attempt): bool {
                    if ($attempt->attemptNumber > 2) {
                        ContractAssertions::fail(new \AssertionError('Native smoke scenario exceeded the attempt bound.'));
                    }
                    return true;
                })));
            same(2, $calls); same(2, $report->unwrap());
            same(StopReason::AttemptsExhausted, $report->reason);
            same(true, $report->elapsedMilliseconds >= $report->lastAttempt->elapsedMilliseconds);
        },
        'run reports nonretryable errors and explicitly retries allowed errors' => static function (): void {
            $error = new \TypeError('operation failed'); $time = new FakeTime(); $calls = 0;
            $backoff = new Backoff(3); $executor = new RetryExecutor($time, $time);
            $report = $executor->run(static function () use (&$calls, $error): never { ++$calls; throw $error; },
                new RetryPolicy(3, $backoff, new RetryOnException(RuntimeException::class)));
            same(1, $calls); same(StopReason::ConditionDeclined, $report->reason);
            same($error, $report->lastAttempt->exception); same($error, raises(\TypeError::class, $report->unwrap(...)));
            same([], $backoff->ordinals); same([], $time->sleeps);
            $calls = 0;
            $report = $executor->run(static function () use (&$calls, $error): string {
                if (++$calls === 1) { throw $error; }
                return 'recovered';
            }, new RetryPolicy(3, $backoff, new RetryOnException(\TypeError::class)));
            same('recovered', $report->unwrap()); same(2, $calls);
            same(StopReason::ConditionDeclined, $report->reason); same([1], $backoff->ordinals);
            same([3], $time->sleeps); same(3, $report->elapsedMilliseconds);
        },
        'execute forwards observers and preserves exhausted outcomes' => static function (): void {
            $first = new RuntimeException('transient'); $last = new RuntimeException('terminal');
            foreach ([new \stdClass(), false, $last] as $outcome) {
                $time = new FakeTime(); $calls = 0; $events = [];
                $executor = new RetryExecutor($time, $time);
                $policy = new RetryPolicy(2, new Backoff(4), new RetryOnException(RuntimeException::class));
                $operation = static function () use (&$calls, $first, $outcome): mixed {
                    if (++$calls === 1) { throw $first; }
                    if ($outcome instanceof RuntimeException) { throw $outcome; }
                    return $outcome;
                };
                $observer = static function (RetryAttempt $attempt, int $delay) use (&$events): void {
                    $events[] = [$attempt->attemptNumber, $attempt->exception, $delay];
                };
                if ($outcome instanceof RuntimeException) {
                    same($outcome, raises(RuntimeException::class, static fn() => $executor->execute($operation, $policy, $observer)));
                } else {
                    same($outcome, $executor->execute($operation, $policy, $observer));
                }
                same(2, $calls); same([[1, $first, 4]], $events); same([4], $time->sleeps);
            }
        },
        'execute and run unwrap preserve identical traces and terminal values in every stop phase' => static function (): void {
            foreach (['declined', 'attempts', 'expired', 'backoff', 'observer', 'oversleep', 'failure'] as $scenario) {
                $failure = new RuntimeException('original operation failure');
                $value = new \stdClass();
                $run = static function (bool $report) use ($scenario, $failure, $value): array {
                    $time = new FakeTime();
                    $events = [];
                    $calls = 0;
                    $backoff = new class($time, $scenario) implements \Componenta\Backoff\BackoffInterface {
                        public array $ordinals = [];
                        public function __construct(private FakeTime $time, private string $scenario) {}
                        public function delayFor(int $retryOrdinal): int
                        {
                            $this->ordinals[] = $retryOrdinal;
                            if ($this->scenario === 'backoff') { $this->time->now += 9; }
                            return 3;
                        }
                    };
                    if ($scenario === 'oversleep') { $time->oversleep = 10; }
                    $condition = new CallbackCondition(static function (RetryAttempt $attempt) use (&$events, $scenario): bool {
                        $events[] = ['classify', $attempt->attemptNumber, $attempt->elapsedMilliseconds, $attempt->result, $attempt->exception];
                        return $scenario !== 'declined';
                    });
                    $policy = new RetryPolicy($scenario === 'attempts' ? 1 : 2, $backoff, $condition, 10);
                    $operation = static function () use ($time, &$events, &$calls, $scenario, $failure, $value): mixed {
                        $events[] = ['operation', ++$calls, $time->now];
                        $time->now += $scenario === 'expired' ? 10 : 1;
                        if ($scenario === 'failure') { throw $failure; }
                        return $value;
                    };
                    $observer = static function (RetryAttempt $attempt, int $delay) use ($time, &$events, $scenario): void {
                        $events[] = ['wait', $attempt->attemptNumber, $delay];
                        if ($scenario === 'observer') { $time->now += 6; }
                    };
                    $executor = new RetryExecutor($time, $time);
                    try {
                        $result = $report ? $executor->run($operation, $policy, $observer)->unwrap() : $executor->execute($operation, $policy, $observer);
                    } catch (RuntimeException $error) {
                        $result = $error;
                    }
                    return [$result, $events, $backoff->ordinals, $time->sleeps, $time->now, $calls];
                };
                $reference = $run(true);
                $actual = $run(false);
                same($reference, $actual);
                same($scenario === 'failure' ? $failure : $value, $actual[0]);
                same($scenario === 'failure' ? 2 : 1, $actual[5]);
            }
        },
        'maximum integral nanosecond interval preserves exact millisecond reports and budget arithmetic' => static function (): void {
            $time = new FakeTime(); $calls = 0;
            $maximum = intdiv(PHP_INT_MAX, 1_000_000);
            $report = (new RetryExecutor($time, $time))->run(static function () use ($time, &$calls, $maximum): int {
                $time->now += ++$calls === 1 ? $maximum - 1 : 1;
                return $calls;
            }, new RetryPolicy(3, new Backoff(0), new CallbackCondition(retryFirstAttempt(...)), $maximum));
            same(2, $calls); same([], $time->sleeps);
            same($maximum, $report->elapsedMilliseconds);
            same($maximum, $report->lastAttempt->elapsedMilliseconds);
            same(StopReason::ConditionDeclined, $report->reason); same(2, $report->unwrap());
            $time = new FakeTime();
            $report = (new RetryExecutor($time, $time))->run(static fn() => false,
                new RetryPolicy(2, new Backoff(0), new CallbackCondition(static fn() => true), PHP_INT_MAX, static fn() => PHP_INT_MAX));
            same(StopReason::TimeBudgetExhausted, $report->reason);
            same(1, $report->lastAttempt->attemptNumber); same([], $time->sleeps);
        },
        'invalid callback values never become retry decisions or delays through coercion' => static function (): void {
            foreach ([null, 0, 1, '', '0', 'true', 0.0, 1.0, NAN, INF, [], new \stdClass()] as $invalid) {
                $time = new FakeTime(); $calls = 0; $backoff = new Backoff(2);
                $executor = new RetryExecutor($time, $time);
                $operation = static function () use (&$calls): int { return ++$calls; };
                raises(UnexpectedValueException::class, static fn() => $executor->run($operation,
                    new RetryPolicy(2, $backoff, new CallbackCondition(static fn() => $invalid))));
                same(1, $calls); same([], $backoff->ordinals); same([], $time->sleeps);
                if (!is_int($invalid)) {
                    raises(UnexpectedValueException::class, static fn() => $executor->run($operation,
                        new RetryPolicy(2, $backoff, new CallbackCondition(static fn() => true), null, static fn() => $invalid)));
                    same(2, $calls); same([1], $backoff->ordinals); same([], $time->sleeps);
                }
            }
            foreach ([false, true] as $invalid) {
                $time = new FakeTime(); $backoff = new Backoff(2);
                raises(UnexpectedValueException::class, static fn() => (new RetryExecutor($time, $time))->run(static fn() => null,
                    new RetryPolicy(2, $backoff, new CallbackCondition(static fn() => true), null, static fn() => $invalid)));
                same([1], $backoff->ordinals); same([], $time->sleeps);
            }
        },
        'clock faults abort at each observed phase with or without a time budget' => static function (): void {
            foreach ([null, 500] as $budget) {
                foreach ([false, true] as $withFloor) {
                    foreach ([false, true] as $withHook) {
                        $phases = ['start', 'operation1', 'condition1', 'backoff'];
                        if ($withFloor) { $phases[] = 'floor'; }
                        if ($withHook) { $phases[] = 'hook'; }
                        array_push($phases, 'sleep', 'operation2', 'condition2');
                        // Backoff and floor form one observation boundary when both run.
                        $observed = $withFloor ? array_diff($phases, ['backoff']) : $phases;
                        foreach ($observed as $faultPhase) {
                            foreach ([false, true] as $throwClockError) {
                                $state = (object) ['phase' => 'start', 'now' => 100, 'events' => ['start']];
                                $advance = static function (string $phase) use ($state): void {
                                    $state->phase = $phase;
                                    $state->now += 10;
                                    $state->events[] = $phase;
                                };
                                $failure = new \LogicException('Clock fault at ' . $faultPhase);
                                $clock = new class($state, $faultPhase, $throwClockError, $failure) implements \Componenta\Clock\MonotonicClockInterface {
                                    private ?int $previous = null;
                                    public function __construct(private \stdClass $state, private string $faultPhase,
                                        private bool $throwClockError, private \LogicException $failure) {}
                                    public function nowNanoseconds(): int {
                                        if ($this->state->phase === $this->faultPhase) {
                                            if ($this->throwClockError) { throw $this->failure; }
                                            // Later faults remain above the origin: checking only the
                                            // start tick is insufficient to detect this regression.
                                            return ($this->previous ?? 0) - 1;
                                        }
                                        return $this->previous = $this->state->now * 1_000_000;
                                    }
                                };
                                $backoff = new class($advance) implements \Componenta\Backoff\BackoffInterface {
                                    public function __construct(private \Closure $advance) {}
                                    public function delayFor(int $retryOrdinal): int {
                                        same(1, $retryOrdinal);
                                        ($this->advance)('backoff');
                                        return 10;
                                    }
                                };
                                $sleeper = new class($advance) implements \Componenta\Clock\SleeperInterface {
                                    public function __construct(private \Closure $advance) {}
                                    public function sleepMicroseconds(int $microseconds): void {
                                        same(10_000, $microseconds);
                                        ($this->advance)('sleep');
                                    }
                                };
                                $calls = 0;
                                $operation = static function () use ($advance, &$calls): never {
                                    $advance('operation' . ++$calls);
                                    throw new RuntimeException('Operation failure ' . $calls);
                                };
                                $condition = new CallbackCondition(static function (RetryAttempt $attempt) use ($advance): bool {
                                    $advance('condition' . $attempt->attemptNumber);
                                    return true;
                                });
                                $floor = $withFloor ? static function () use ($advance): int { $advance('floor'); return 0; } : null;
                                $hook = $withHook ? static function () use ($advance): void { $advance('hook'); } : null;
                                $policy = new RetryPolicy(2, $backoff, $condition, $budget, $floor);
                                $error = raises($throwClockError ? \LogicException::class : RuntimeException::class,
                                    static fn() => (new RetryExecutor($sleeper, $clock))->run($operation, $policy, $hook));
                                if ($throwClockError) { same($failure, $error); }
                                same(array_slice($phases, 0, array_search($faultPhase, $phases, true) + 1), $state->events);
                            }
                        }
                    }
                }
            }
        },
    ];
}
