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
            $report = (new RetryExecutor(new ManualSleeper($clock), $clock))->run(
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
                    (new RetryExecutor($sleeper, $clock))->run(static function () use (&$calls): int { return ++$calls; },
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
            $report = (new RetryExecutor($time, $time))->run(static fn() => false,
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
