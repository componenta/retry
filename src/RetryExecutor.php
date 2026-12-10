<?php

declare(strict_types=1);

namespace Componenta\Retry;

use Componenta\Clock\MonotonicClock;
use Componenta\Clock\MonotonicClockInterface;
use Componenta\Clock\NativeSleeper;
use Componenta\Clock\SleeperInterface;
use Componenta\Clock\Stopwatch;
use OverflowException;
use Throwable;
use UnexpectedValueException;

final readonly class RetryExecutor
{
    public function __construct(
        private SleeperInterface $sleeper = new NativeSleeper(),
        private MonotonicClockInterface $clock = new MonotonicClock(),
    ) {}

    /**
     * @template T
     * @param callable(): T $operation
     * @param (callable(RetryAttempt<mixed>, int): void)|null $beforeWait
     * @return T
     */
    public function execute(callable $operation, RetryPolicy $policy, ?callable $beforeWait = null): mixed
    {
        return $this->invoke($operation, $policy, $beforeWait, false)->unwrap();
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @param (callable(RetryAttempt<mixed>, int): void)|null $beforeWait
     * @return RetryReport<T>
     */
    public function run(callable $operation, RetryPolicy $policy, ?callable $beforeWait = null): RetryReport
    {
        return $this->invoke($operation, $policy, $beforeWait, true);
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @param (callable(RetryAttempt<mixed>, int): void)|null $beforeWait
     * @return ($report is true ? RetryReport<T> : RetryAttempt<T>)
     */
    private function invoke(callable $operation, RetryPolicy $policy, ?callable $beforeWait, bool $report): RetryReport|RetryAttempt
    {
        $timer = new Stopwatch($this->clock);
        $number = 1;
        $budget = $policy->maxElapsedMilliseconds;
        while (true) {
            // Deliberately catch only the operation, never policy or I/O collaborators.
            try {
                $value = $operation();
                $exception = null;
            } catch (Throwable $exception) {
                $value = null;
            }
            $elapsed = self::milliseconds($timer->elapsedNanoseconds());
            $attempt = $exception === null
                ? RetryAttempt::returned($number, $elapsed, $value)
                : RetryAttempt::thrown($number, $elapsed, $exception);
            $retry = $policy->condition->shouldRetry($attempt);
            $elapsed = self::milliseconds($timer->elapsedNanoseconds());
            if (!$retry) {
                return $report ? new RetryReport($attempt, StopReason::ConditionDeclined, $elapsed) : $attempt;
            }
            if ($number === $policy->maxAttempts) {
                return $report ? new RetryReport($attempt, StopReason::AttemptsExhausted, $elapsed) : $attempt;
            }
            if ($budget !== null && $elapsed >= $budget) {
                return $report ? new RetryReport($attempt, StopReason::TimeBudgetExhausted, $elapsed) : $attempt;
            }

            $delay = $policy->backoff->delayFor($number);
            if ($delay < 0) {
                throw new UnexpectedValueException('Backoff returned a negative delay.');
            }
            if ($policy->minimumDelay !== null) {
                /** @var mixed $minimum */
                // Unpack a temporary array so a by-reference callable cannot
                // replace the executor's snapshot variable. Payload identity is shared.
                $minimum = ($policy->minimumDelay)(...[$attempt]);
                if (!is_int($minimum) || $minimum < 0) {
                    throw new UnexpectedValueException('Minimum delay must be a nonnegative integer.');
                }
                $delay = max($delay, $minimum);
            }
            $sample = $timer->elapsedNanoseconds();
            $elapsed = self::milliseconds($sample);
            if (!$this->fits($budget, $elapsed, $delay)) {
                return $report ? new RetryReport($attempt, StopReason::TimeBudgetExhausted, $elapsed) : $attempt;
            }

            if ($beforeWait !== null) {
                // A notification must not grant write access to validated state.
                $beforeWait(...[$attempt, $delay]);
                $sample = $timer->elapsedNanoseconds();
                $elapsed = self::milliseconds($sample);
                if (!$this->fits($budget, $elapsed, $delay)) {
                    return $report ? new RetryReport($attempt, StopReason::TimeBudgetExhausted, $elapsed) : $attempt;
                }
            }
            $elapsed = $delay > 0
                ? $this->wait($timer, $sample, $delay, $budget)
                : self::milliseconds($timer->elapsedNanoseconds());
            if ($budget !== null && $elapsed >= $budget) {
                return $report ? new RetryReport($attempt, StopReason::TimeBudgetExhausted, $elapsed) : $attempt;
            }
            // Admission is committed at the last budget check. Preserve the last
            // outcome until then, but release our references before the next call.
            // Destructors may run here; their failures are not operation failures.
            unset($value, $exception, $attempt);
            ++$number;
        }
    }

    /** Measure the whole wait, even if an interruptible sleeper returns early. */
    private function wait(Stopwatch $timer, int|float $started, int $delay, ?int $budget): int
    {
        $completed = 0;
        $fraction = 0;
        while (true) {
            // Keep each request below the native Windows unsigned-microsecond
            // limit and avoid multiplying the full (potentially huge) delay.
            $chunk = min($delay - $completed, 3_600_000);
            $remaining = $chunk * 1_000_000 - $fraction;
            $microseconds = is_int($remaining)
                ? intdiv($remaining + 999, 1000)
                : max(1, (int) ceil($remaining / 1000));
            $this->sleeper->sleepMicroseconds($microseconds);
            $sample = $timer->elapsedNanoseconds();
            $elapsed = self::milliseconds($sample);
            if ($budget !== null && $elapsed >= $budget) {
                return $elapsed;
            }
            $waited = $sample - $started;
            $completed = self::milliseconds($waited);
            if ($completed >= $delay) {
                return $elapsed;
            }
            $fraction = is_int($waited) ? $waited % 1_000_000 : fmod($waited, 1_000_000);
        }
    }

    private static function milliseconds(int|float $nanoseconds): int
    {
        if (is_int($nanoseconds) || $nanoseconds < (float) PHP_INT_MAX) {
            return intdiv((int) $nanoseconds, 1_000_000);
        }
        // Beyond the native integer range, every finite binary64 reading
        // is integral. Do not divide the entire value in floating point:
        // rounding can move the result across a millisecond boundary.
        // The exclusive limit and block size are exactly representable.
        if ($nanoseconds >= (PHP_INT_MAX + 1.0) * 1_000_000) {
            throw new OverflowException('Elapsed time exceeds the integer millisecond report range.');
        }
        $block = 4_294_967_296_000_000.0; // 2^32 milliseconds in nanoseconds.
        $remainder = fmod($nanoseconds, $block);
        $high = (int) (($nanoseconds - $remainder) / $block);
        return ($high << 32) + intdiv((int) $remainder, 1_000_000);
    }

    private function fits(?int $budget, int $elapsed, int $delay): bool
    {
        return $budget === null || $delay < $budget - $elapsed;
    }
}
