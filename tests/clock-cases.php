<?php

declare(strict_types=1);

namespace Componenta\Retry\Tests;

use Componenta\Clock\ManualMonotonicClock;
use Componenta\Clock\ManualSleeper;
use Componenta\Clock\MonotonicClockInterface;
use Componenta\Clock\SleeperInterface;
use Componenta\Retry\{CallbackCondition, RetryAttempt, RetryExecutor, RetryPolicy, StopReason};
use OverflowException;
use RuntimeException;

/** @return array<string, \Closure(): void> */
function clockCases(): array
{
    return [
        'shared manual clock and sleeper measure elapsed time from the actual origin' => static function (): void {
            $clock = new ManualMonotonicClock(999_999);
            $starts = [];
            $report = (new RetryExecutor(new ManualSleeper($clock), new BoundedClock($clock)))->run(
                static function () use ($clock, &$starts): int {
                    $starts[] = $clock->nowNanoseconds();
                    $clock->advance(500_000);
                    return count($starts);
                },
                new RetryPolicy(2, new Backoff(1), new CallbackCondition(static fn(RetryAttempt $attempt): bool => $attempt->attemptNumber === 1)),
            );
            same([999_999, 2_499_999], $starts);
            same(2, $report->elapsedMilliseconds);
            same(2, $report->unwrap());
        },
        'long delays are split into bounded waits and elapsed oversleep counts toward the full delay' => static function (): void {
            foreach ([0, 3_600_002] as $oversleep) {
                $time = new FakeTime();
                $time->oversleep = $oversleep;
                $report = (new RetryExecutor($time, $time))->run(static fn() => false,
                    new RetryPolicy(2, new Backoff(7_200_001), new CallbackCondition(static fn() => true)));
                same($oversleep === 0 ? [3_600_000, 3_600_000, 1] : [3_600_000], $time->sleeps);
                same($oversleep === 0 ? 7_200_001 : 7_200_002, $report->elapsedMilliseconds);
                same(2, $report->lastAttempt->attemptNumber);
            }
        },
        'native-sized chunks avoid overflow and a failure never admits another operation' => static function (): void {
            foreach ([1, 2] as $failAt) {
                $clock = new ManualMonotonicClock();
                $failure = new RuntimeException('wait unavailable');
                $sleeper = new class($clock, $failure, $failAt) implements SleeperInterface {
                    public array $requests = [];
                    public function __construct(private ManualMonotonicClock $clock, private RuntimeException $failure, private int $failAt) {}
                    public function sleepMicroseconds(int $microseconds): void {
                        $this->requests[] = $microseconds;
                        if (count($this->requests) === $this->failAt) { throw $this->failure; }
                        $this->clock->advance($microseconds * 1000);
                    }
                };
                $calls = 0;
                $caught = raises(RuntimeException::class, static function () use ($clock, $sleeper, &$calls): void {
                    (new RetryExecutor($sleeper, new BoundedClock($clock)))->run(static function () use (&$calls): int { return ++$calls; },
                        new RetryPolicy(2, new Backoff(PHP_INT_MAX), new CallbackCondition(static fn() => true)));
                });
                same($failure, $caught);
                same(1, $calls);
                same(array_fill(0, $failAt, 3_600_000_000), $sleeper->requests);
            }
        },
        'floating monotonic readings remain supported within representable precision' => static function (): void {
            $time = new class implements MonotonicClockInterface, SleeperInterface {
                public float $now = 0.25;
                public array $requests = [];
                public function nowNanoseconds(): float { return $this->now; }
                public function sleepMicroseconds(int $microseconds): void {
                    $this->requests[] = $microseconds;
                    $this->now += count($this->requests) === 1 ? 500_000.5 : $microseconds * 1000;
                }
            };
            $report = (new RetryExecutor($time, new BoundedClock($time)))->run(static fn() => false,
                new RetryPolicy(2, new Backoff(1), new CallbackCondition(static fn() => true)));
            same([1000, 500], $time->requests);
            same(1, $report->elapsedMilliseconds);
            same(2, $report->lastAttempt->attemptNumber);
        },
        'unrepresentable elapsed time aborts instead of wrapping a millisecond report' => static function (): void {
            $clock = new class implements MonotonicClockInterface {
                public float $now = 0.25;
                public function nowNanoseconds(): float { return $this->now; }
            };
            $classified = 0;
            $policy = new RetryPolicy(2, new Backoff(0), new CallbackCondition(static function () use (&$classified): bool {
                ++$classified; return true;
            }));
            raises(OverflowException::class, static fn() => (new RetryExecutor(clock: $clock))->run(
                static function () use ($clock): bool { $clock->now = 1.0e26; return false; }, $policy));
            same(0, $classified);
        },
        'an interrupted wait after handler work credits only elapsed wait and rounds the final microsecond upward' => static function (): void {
            foreach ([2_999_999, 2_998_999.5, 2_999_000.5] as $partial) {
                $time = new class($partial) implements MonotonicClockInterface, SleeperInterface {
                    public int|float $now = 0;
                    public array $requests = [];
                    public function __construct(private int|float $partial) {}
                    public function nowNanoseconds(): int|float { return $this->now; }
                    public function sleepMicroseconds(int $microseconds): void {
                        $this->requests[] = $microseconds;
                        if ($microseconds <= 0 || count($this->requests) > 2) {
                            throw new RuntimeException('Invalid remaining wait or no progress.');
                        }
                        $this->now += count($this->requests) === 1 ? $this->partial : $microseconds * 1000;
                    }
                };
                $starts = [];
                $report = (new RetryExecutor($time, new BoundedClock($time)))->run(
                    static function () use ($time, &$starts): int {
                        $starts[] = $time->now;
                        $time->now += 5_000_000;
                        return count($starts);
                    },
                    new RetryPolicy(2, new Backoff(3), new CallbackCondition(static fn(RetryAttempt $attempt): bool => $attempt->attemptNumber === 1), 9),
                );
                $expected = match ($partial) {
                    2_999_999 => [[3000, 1], 8_000_999],
                    2_998_999.5 => [[3000, 2], 8_000_999.5],
                    2_999_000.5 => [[3000, 1], 8_000_000.5],
                };
                same($expected[0], $time->requests);
                same([0, $expected[1]], $starts);
                same(2, $report->unwrap());
                same(13, $report->elapsedMilliseconds);
                same(StopReason::ConditionDeclined, $report->reason);
            }
        },
        'large exact and floating elapsed samples report whole milliseconds without narrowing or rounding up' => static function (): void {
            foreach ([
                [9_007_199_254_999_999, 9_007_199_254],
                [9_223_372_036_854_775_808.0, 9_223_372_036_854],
            ] as [$reading, $expected]) {
                $clock = new class implements MonotonicClockInterface {
                    public int|float $now = 0;
                    public function nowNanoseconds(): int|float { return $this->now; }
                };
                $report = (new RetryExecutor(clock: $clock))->run(
                    static function () use ($clock, $reading): string { $clock->now = $reading; return 'ok'; },
                    new RetryPolicy(1, new Backoff(0), new CallbackCondition(static fn() => false)),
                );
                same('ok', $report->unwrap());
                same($expected, $report->elapsedMilliseconds);
                same($expected, $report->lastAttempt->elapsedMilliseconds);
            }
        },
        'a floating duration at the exclusive integer report limit is rejected' => static function (): void {
            $clock = new class implements MonotonicClockInterface {
                public int|float $now = 0;
                public function nowNanoseconds(): int|float { return $this->now; }
            };
            $classified = 0;
            $policy = new RetryPolicy(2, new Backoff(0), new CallbackCondition(static function () use (&$classified): bool {
                ++$classified; return true;
            }));
            raises(OverflowException::class, static fn() => (new RetryExecutor(clock: $clock))->run(
                static function () use ($clock): bool {
                    $clock->now = 9_223_372_036_854_775_808_000_000.0;
                    return false;
                }, $policy));
            same(0, $classified);
        },
        'represented floating nanoseconds are converted to exact whole milliseconds even above the native integer range' => static function (): void {
            // Expected values are exact integer quotients of the represented
            // binary64 numerators, independently evaluated with integer arithmetic.
            foreach ([
                [17_823_238_118_530_998_272.0, 17_823_238_118_530],
                [21_634_788_409_040_193_978_368.0, 21_634_788_409_040_193],
                [1_046_646_345_503_660_218_253_312.0, 1_046_646_345_503_660_218],
                [9_223_372_036_854_774_734_258_176.0, 9_223_372_036_854_774_734],
            ] as [$reading, $expected]) {
                $clock = new class implements MonotonicClockInterface {
                    public int|float $now = 0;
                    public function nowNanoseconds(): int|float { return $this->now; }
                };
                $calls = 0;
                $report = (new RetryExecutor(clock: $clock))->run(
                    static function () use ($clock, $reading, &$calls): int { $clock->now = $reading; return ++$calls; },
                    new RetryPolicy(2, new Backoff(0), new CallbackCondition(static fn(RetryAttempt $attempt): bool => $attempt->attemptNumber === 1), $expected + 1),
                );
                same(2, $calls);
                same(2, $report->unwrap());
                same($expected, $report->elapsedMilliseconds);
                same($expected, $report->lastAttempt->elapsedMilliseconds);
                same(StopReason::ConditionDeclined, $report->reason);
            }
        },
        'a partial wait in the last available millisecond still completes its approved delay' => static function (): void {
            $clock = new ManualMonotonicClock();
            $sleeper = new class($clock) implements SleeperInterface {
                public array $requests = [];
                public function __construct(private ManualMonotonicClock $clock) {}
                public function sleepMicroseconds(int $microseconds): void
                {
                    $this->requests[] = $microseconds;
                    if (count($this->requests) > 2 || $microseconds <= 0) {
                        throw new RuntimeException('Unexpected wait request.');
                    }
                    $this->clock->advance(count($this->requests) === 1 ? 2_750_000 : $microseconds * 1000);
                }
            };
            $starts = [];
            $report = (new RetryExecutor($sleeper, new BoundedClock($clock)))->run(
                static function () use ($clock, &$starts): int {
                    $starts[] = $clock->nowNanoseconds();
                    if (count($starts) === 1) { $clock->advance(5_500_000); }
                    return count($starts);
                },
                new RetryPolicy(2, new Backoff(3), new CallbackCondition(static fn(RetryAttempt $attempt): bool => $attempt->attemptNumber === 1), 9),
            );
            same([3000, 250], $sleeper->requests);
            same([0, 8_500_000], $starts);
            same(2, $report->unwrap());
            same(8, $report->elapsedMilliseconds);
            same(StopReason::ConditionDeclined, $report->reason);
        },
        'an integer to float clock transition cannot admit a retry one nanosecond early' => static function (): void {
            foreach ([0, 0.25] as $origin) {
                $time = new class($origin) implements MonotonicClockInterface, SleeperInterface {
                    public array $requests = [];
                    public int|float $now;
                    public function __construct(int|float $origin) { $this->now = $origin; }
                    public function nowNanoseconds(): int|float { return $this->now; }
                    public function sleepMicroseconds(int $microseconds): void
                    {
                        $this->requests[] = $microseconds;
                        $this->now = match (count($this->requests)) {
                            1 => PHP_INT_MAX + 1.0,
                            2 => (PHP_INT_MAX + 1.0) + 2048.0,
                            default => throw new RuntimeException('Unexpected additional wait.'),
                        };
                    }
                };
                $starts = [];
                $report = (new RetryExecutor($time, new BoundedClock($time)))->run(
                    static function () use ($time, &$starts): int {
                        $starts[] = $time->now;
                        if (count($starts) === 1) {
                            $time->now = PHP_INT_MAX - 999_998;
                        }
                        return count($starts);
                    },
                    new RetryPolicy(2, new Backoff(1), new CallbackCondition(static fn(RetryAttempt $attempt): bool => $attempt->attemptNumber === 1)),
                );
                // The first wait advances 999999 ns, not the 1000448 ns
                // produced by subtracting an int from a rounded binary64 tick.
                // The remaining nanosecond requires a one-microsecond request.
                same([1000, 1], $time->requests);
                same([$origin, (PHP_INT_MAX + 1.0) + 2048.0], $starts);
                same(2, $report->unwrap());
                same(StopReason::ConditionDeclined, $report->reason);
            }
        },
        'invalid shared clock readings stop admission before any operation' => static function (): void {
            foreach ([-1, -0.5, INF, NAN] as $reading) {
                $clock = new class($reading) implements MonotonicClockInterface {
                    public function __construct(private int|float $reading) {}
                    public function nowNanoseconds(): int|float { return $this->reading; }
                };
                $calls = 0;
                raises(RuntimeException::class, static function () use ($clock, &$calls): void {
                    (new RetryExecutor(clock: $clock))->run(static function () use (&$calls): int { return ++$calls; },
                        new RetryPolicy(2, new Backoff(0), new CallbackCondition(static fn() => true)));
                });
                same(0, $calls);
            }
        },
    ];
}
