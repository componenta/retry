<?php

declare(strict_types=1);

namespace Componenta\Retry\Tests;

use Componenta\Clock\{SleeperInterface};
use Componenta\Retry\{CallbackCondition, RetryAttempt, RetryExecutor, RetryOnException, RetryPolicy, StopReason};
use RuntimeException;

/** @return array<string, \Closure(): void> */
function callbackCases(): array
{
    return [
        'minimum delay callback cannot replace the terminal returned outcome' => static function (): void {
            $time = new FakeTime(); $calls = 0; $value = new \stdClass(); $seen = [];
            $report = (new RetryExecutor($time, $time))->run(
                static function () use (&$calls, $value): object { ++$calls; return $value; },
                new RetryPolicy(2, new Backoff(10), new CallbackCondition(static fn() => true), 10,
                    static function (RetryAttempt &$attempt) use (&$seen): int {
                        $seen[] = $attempt;
                        $attempt = RetryAttempt::returned(999, 0, 'replacement');
                        return 0;
                    }));
            same(1, $calls); same([], $time->sleeps);
            same(StopReason::TimeBudgetExhausted, $report->reason);
            same([$report->lastAttempt], $seen); same(1, $report->lastAttempt->attemptNumber);
            same($value, $report->unwrap());
        },
        'minimum delay callback cannot replace a thrown outcome' => static function (): void {
            $time = new FakeTime(); $error = new RuntimeException();
            $report = (new RetryExecutor($time, $time))->run(static fn() => throw $error,
                new RetryPolicy(2, new Backoff(10), new RetryOnException(RuntimeException::class), 10,
                    static function (RetryAttempt &$attempt): int {
                        $attempt = RetryAttempt::returned(1, 0, false);
                        return 10;
                    }));
            same(StopReason::TimeBudgetExhausted, $report->reason);
            same($error, $report->lastAttempt->exception);
            same($error, raises(RuntimeException::class, $report->unwrap(...)));
        },
        'before wait callback cannot change the approved delay' => static function (): void {
            foreach ([0, -1, 100, 'bad'] as $replacement) {
                $time = new FakeTime(); $calls = 0; $observed = [];
                $report = (new RetryExecutor($time, $time))->run(
                    static function () use (&$calls): int { return ++$calls; },
                    new RetryPolicy(2, new Backoff(10), new CallbackCondition(static fn() => true), 20),
                    static function (RetryAttempt $attempt, int &$delay) use ($replacement, &$observed): void {
                        $observed[] = [$attempt->attemptNumber, $delay];
                        $delay = $replacement;
                    });
                same([[1, 10]], $observed); same([10], $time->sleeps);
                same(2, $calls); same(2, $report->unwrap());
                same(StopReason::AttemptsExhausted, $report->reason);
                same(10, $report->elapsedMilliseconds);
            }
        },
        'before wait callback cannot replace the report snapshot when retry is denied' => static function (): void {
            $time = new FakeTime(); $seen = []; $value = new \stdClass();
            $report = (new RetryExecutor($time, $time))->run(static fn() => $value,
                new RetryPolicy(2, new Backoff(5), new CallbackCondition(static fn() => true), 10),
                static function (RetryAttempt &$attempt, int &$delay) use ($time, &$seen): void {
                    $seen[] = $attempt;
                    $attempt = RetryAttempt::returned(999, 0, false);
                    $delay = 0;
                    $time->now += 5;
                });
            same([], $time->sleeps); same(StopReason::TimeBudgetExhausted, $report->reason);
            same([$report->lastAttempt], $seen); same($value, $report->unwrap());
            same(5, $report->elapsedMilliseconds);
        },
        'retained callback parameter references cannot corrupt later state' => static function (): void {
            $time = new FakeTime(); $references = new \stdClass(); $value = new \stdClass();
            $sleeper = new class($time, $references) implements SleeperInterface {
                public function __construct(private FakeTime $time, private \stdClass $references) {}
                public function sleepMicroseconds(int $microseconds): void {
                    $this->references->attempt = RetryAttempt::returned(99, 0, false);
                    $this->references->delay = -1;
                    $this->time->sleepMicroseconds($microseconds);
                }
            };
            $time->oversleep = 10;
            $report = (new RetryExecutor($sleeper, $time))->run(static fn() => $value,
                new RetryPolicy(2, new Backoff(5), new CallbackCondition(static fn() => true), 10),
                static function (RetryAttempt &$attempt, int &$delay) use ($references): void {
                    $references->attempt = &$attempt;
                    $references->delay = &$delay;
                });
            same([5], $time->sleeps); same(StopReason::TimeBudgetExhausted, $report->reason);
            same(1, $report->lastAttempt->attemptNumber); same($value, $report->unwrap());
            same(99, $references->attempt->attemptNumber); same(-1, $references->delay);
        },
        'callback isolation preserves intentionally shared payload objects' => static function (): void {
            $time = new FakeTime(); $value = (object) ['visits' => 0]; $seen = [];
            $condition = new CallbackCondition(static function (RetryAttempt &$attempt) use (&$seen): bool {
                $seen[] = $attempt->attemptNumber;
                ++$attempt->result->visits;
                $attempt = RetryAttempt::returned(99, 0, false);
                return true;
            });
            $report = (new RetryExecutor($time, $time))->run(static fn() => $value,
                new RetryPolicy(2, new Backoff(5), $condition, 10,
                    static function (RetryAttempt &$attempt): int { ++$attempt->result->visits; return 0; }),
                static function (RetryAttempt &$attempt, int &$delay): void { ++$attempt->result->visits; });
            same([1, 2], $seen); same($value, $report->unwrap()); same(4, $value->visits);
            same([5], $time->sleeps); same(2, $report->lastAttempt->attemptNumber);
        },
    ];
}
