<?php

declare(strict_types=1);

namespace Componenta\Retry\Tests;

use Componenta\Backoff\BackoffInterface;
use Componenta\Retry\{CallbackCondition, MonotonicClockInterface, NativeMonotonicClock, NativeSleeper, RetryAttempt, RetryExecutor, RetryOnException, RetryPolicy, StopReason};
use LogicException;
use RuntimeException;

/** @return array<string, \Closure(): void> */
function edgeCases(): array
{
    return [
        'native long sleeps stay inside platform microsecond limits' => static function (): void {
            $calls = [];
            NativeCalls::$sleep = static function (int $seconds, int $nanoseconds) use (&$calls): bool {
                $calls[] = [$seconds, $nanoseconds];
                // Reject requests which would exceed the unsigned 32-bit microsecond
                // argument in PHP 8.4's Windows nanosleep implementation.
                same(true, $seconds * 1_000_000 + intdiv($nanoseconds, 1000) <= 4_294_967_295);
                return true;
            };
            try {
                $sleeper = new NativeSleeper();
                $sleeper->sleep(0);
                same([], $calls);
                $sleeper->sleep(7_200_001);
                same(true, count($calls) > 1);
                same(7_200_001, array_sum(array_map(
                    static fn(array $call): int => $call[0] * 1000 + intdiv($call[1], 1_000_000), $calls)));
                $calls = [];
                $sleeper->sleep(1234);
                same([[1, 234_000_000]], $calls);
            } finally {
                NativeCalls::$sleep = null;
            }
        },
        'native sleep resumes interruptions within the same chunk' => static function (): void {
            $calls = [];
            $responses = [['seconds' => 3, 'nanoseconds' => 999_999_999], ['seconds' => 0, 'nanoseconds' => 1]];
            NativeCalls::$sleep = static function (int $seconds, int $nanoseconds) use (&$calls, &$responses): array|bool {
                $calls[] = [$seconds, $nanoseconds];
                return array_shift($responses) ?? true;
            };
            try {
                (new NativeSleeper())->sleep(7_200_001);
                same([[4, 0], [0, 1000]], array_slice($calls, 1, 2));
                same(7_200_001, array_sum(array_map(static fn(array $call): int =>
                    $call[0] * 1000 + intdiv($call[1], 1_000_000), [$calls[0], ...array_slice($calls, 3)])));
                same([], $responses);
            } finally {
                NativeCalls::$sleep = null;
            }
        },
        'native sleep failure stops before another chunk' => static function (): void {
            $calls = [];
            NativeCalls::$sleep = static function (int $seconds, int $nanoseconds) use (&$calls): bool {
                $calls[] = [$seconds, $nanoseconds];
                return false;
            };
            try {
                $error = raises(RuntimeException::class, static fn() => (new NativeSleeper())->sleep(PHP_INT_MAX));
                same('Native sleep failed.', $error->getMessage());
                same(1, count($calls));
                same(true, $calls[0][0] * 1_000_000 + intdiv($calls[0][1], 1000) <= 4_294_967_295);
            } finally {
                NativeCalls::$sleep = null;
            }
        },
        'native clock uses integer nanoseconds and rejects unavailable ticks' => static function (): void {
            $clock = new NativeMonotonicClock();
            try {
                foreach ([false, -1, 0.5] as $invalid) {
                    NativeCalls::$clock = static fn(bool $numeric) => $invalid;
                    raises(RuntimeException::class, $clock->nowMilliseconds(...));
                }
                NativeCalls::$clock = static function (bool $numeric): int {
                    same(true, $numeric);
                    return PHP_INT_MAX;
                };
                same(intdiv(PHP_INT_MAX, 1_000_000), $clock->nowMilliseconds());
                foreach ([0, 999_999] as $tick) {
                    NativeCalls::$clock = static fn(bool $numeric): int => $tick;
                    same(0, $clock->nowMilliseconds());
                }
            } finally {
                NativeCalls::$clock = null;
            }
        },
        'retry boundary permits one remaining millisecond but not equality' => static function (): void {
            foreach ([4, 5, 6] as $delay) {
                $time = new FakeTime(); $calls = 0; $snapshots = [];
                $condition = new CallbackCondition(static function (RetryAttempt $attempt) use (&$snapshots): bool {
                    $snapshots[] = [$attempt->attemptNumber, $attempt->elapsedMilliseconds, $attempt->result];
                    return true;
                });
                $report = (new RetryExecutor($time, $time))->run(static function () use ($time, &$calls): int {
                    $time->now += 2;
                    return ++$calls;
                }, new RetryPolicy(2, new Backoff($delay), $condition, 7));
                same($delay === 4 ? [[1, 2, 1], [2, 8, 2]] : [[1, 2, 1]], $snapshots);
                same($delay === 4 ? [4] : [], $time->sleeps);
                same($delay === 4 ? StopReason::AttemptsExhausted : StopReason::TimeBudgetExhausted, $report->reason);
                same($calls, $report->unwrap());
            }
        },
        'backoff time and minimum floor failure are accounted for' => static function (): void {
            $time = new FakeTime(); $calls = 0; $failure = new LogicException();
            $operation = static function () use (&$calls): bool { ++$calls; return false; };
            $backoff = new class($time) implements BackoffInterface {
                public function __construct(private FakeTime $time) {}
                public function delayFor(int $retryOrdinal): int { $this->time->now += 3; return 2; }
            };
            $retry = new RetryExecutor($time, $time); $condition = new CallbackCondition(static fn() => true);
            $report = $retry->run($operation, new RetryPolicy(2, $backoff, $condition, 5));
            same(StopReason::TimeBudgetExhausted, $report->reason); same(3, $report->elapsedMilliseconds);
            same([], $time->sleeps); same(1, $calls);
            same($failure, raises(LogicException::class, static fn() => $retry->run($operation,
                new RetryPolicy(2, new Backoff(), $condition, null, static fn() => throw $failure))));
            same(2, $calls); same([], $time->sleeps);
        },
        'initial and subsequent clock failures preserve identity' => static function (): void {
            foreach ([1, 2, 3, 4, 5] as $failOn) {
                $error = new LogicException(); $clock = new class($failOn, $error) implements MonotonicClockInterface {
                    public int $calls = 0;
                    public function __construct(private int $failOn, private LogicException $error) {}
                    public function nowMilliseconds(): int {
                        if (++$this->calls === $this->failOn) { throw $this->error; }
                        return 0;
                    }
                };
                $calls = 0; $sleeper = new FakeTime();
                $retry = new RetryExecutor($sleeper, $clock);
                $operation = static function () use (&$calls): bool { ++$calls; return false; };
                same($error, raises(LogicException::class, static fn() => $retry->run($operation,
                    new RetryPolicy(3, new Backoff(0), new CallbackCondition(static fn() => true)))));
                same($failOn === 1 ? 0 : 1, $calls); same([], $sleeper->sleeps);
            }
        },
        'mixed exception and success transitions never leak previous outcome' => static function (): void {
            $time = new FakeTime(); $first = new RuntimeException(); $last = new LogicException();
            $outcomes = []; $values = [false, $first, null, $last]; $calls = 0;
            $condition = new CallbackCondition(static function (RetryAttempt $attempt) use (&$outcomes): bool {
                $outcomes[] = [$attempt->attemptNumber, $attempt->result, $attempt->exception];
                return true;
            });
            $report = (new RetryExecutor($time, $time))->run(static function () use (&$calls, $values): mixed {
                $value = $values[$calls++];
                if ($value instanceof \Throwable) { throw $value; }
                return $value;
            }, new RetryPolicy(4, new Backoff(0), $condition));
            same([[1, false, null], [2, null, $first], [3, null, null], [4, null, $last]], $outcomes);
            same(StopReason::AttemptsExhausted, $report->reason);
            same($last, raises(LogicException::class, $report->unwrap(...)));
        },
        'a previous returned object is not retained through later exceptions' => static function (): void {
            $time = new FakeTime(); $calls = 0; $reference = null;
            $condition = new CallbackCondition(static function (RetryAttempt $attempt) use (&$reference): bool {
                if ($attempt->attemptNumber === 1) {
                    $reference = \WeakReference::create($attempt->result);
                    same($attempt->result, $reference->get());
                } else {
                    same(null, $reference->get());
                }
                return true;
            });
            $report = (new RetryExecutor($time, $time))->run(static function () use (&$calls): object {
                if (++$calls > 1) { throw new RuntimeException(); }
                return new \stdClass();
            }, new RetryPolicy(3, new Backoff(0), $condition));
            same(3, $calls); same(StopReason::AttemptsExhausted, $report->reason);
        },
        'constant cost retry schedule matches independent closed form' => static function (): void {
            foreach ([1, 2, 4] as $limit) {
                foreach ([1, 2, 4, 5] as $acceptAt) {
                    foreach ([null, 1, 2, 3, 5, 8, 13] as $budget) {
                        foreach ([0, 1, 3] as $work) {
                            foreach ([0, 1, 4] as $delay) {
                                foreach ([0, 2] as $classCost) {
                                    $time = new FakeTime(); $backoff = new Backoff($delay); $calls = 0;
                                    $period = $work + $classCost + $delay;
                                    $timeLimit = $budget === null || $period === 0
                                        ? PHP_INT_MAX : 1 + intdiv($budget - 1, $period);
                                    $expected = min($limit, $acceptAt, $timeLimit);
                                    $reason = $expected === $acceptAt ? StopReason::ConditionDeclined
                                        : ($expected === $limit ? StopReason::AttemptsExhausted : StopReason::TimeBudgetExhausted);
                                    $report = (new RetryExecutor($time, $time))->run(
                                        static function () use ($time, $work, &$calls): int { $time->now += $work; return ++$calls; },
                                        new RetryPolicy($limit, $backoff, new CallbackCondition(
                                            static function (RetryAttempt $attempt) use ($time, $classCost, $acceptAt): bool {
                                                $time->now += $classCost;
                                                return $attempt->attemptNumber < $acceptAt;
                                            }), $budget));
                                    same($expected, $calls);
                                    same($expected, $report->unwrap());
                                    same($expected, $report->lastAttempt->attemptNumber);
                                    same($reason, $report->reason);
                                    same(($expected - 1) * $period + $work, $report->lastAttempt->elapsedMilliseconds);
                                    same(($expected - 1) * $period + $work + $classCost, $report->elapsedMilliseconds);
                                    same($delay > 0 ? array_fill(0, $expected - 1, $delay) : [], $time->sleeps);
                                    $computed = $expected - 1;
                                    if ($reason === StopReason::TimeBudgetExhausted && $report->elapsedMilliseconds < $budget) { ++$computed; }
                                    same($computed > 0 ? range(1, $computed) : [], $backoff->ordinals);
                                }
                            }
                        }
                    }
                }
            }
        },
        'interface exception classification uses explicit throwable ancestry' => static function (): void {
            $condition = new RetryOnException(\Throwable::class);
            same(true, $condition->shouldRetry(RetryAttempt::thrown(1, 0, new \TypeError())));
            same(false, $condition->shouldRetry(RetryAttempt::returned(1, 0, new \TypeError())));
        },
    ];
}
