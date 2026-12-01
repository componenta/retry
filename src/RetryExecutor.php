<?php

declare(strict_types=1);

namespace Componenta\Retry;

use Throwable;
use UnexpectedValueException;

final readonly class RetryExecutor
{
    public function __construct(
        private SleeperInterface $sleeper = new NativeSleeper(),
        private MonotonicClockInterface $clock = new NativeMonotonicClock(),
    ) {}

    /**
     * @template T
     * @param callable(): T $operation
     * @param (callable(RetryAttempt<mixed>, int): void)|null $beforeWait
     * @return T
     */
    public function execute(callable $operation, RetryPolicy $policy, ?callable $beforeWait = null): mixed
    {
        return $this->run($operation, $policy, $beforeWait)->unwrap();
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @param (callable(RetryAttempt<mixed>, int): void)|null $beforeWait
     * @return RetryReport<T>
     */
    public function run(callable $operation, RetryPolicy $policy, ?callable $beforeWait = null): RetryReport
    {
        $start = $lastTick = $this->readTick();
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
            $elapsed = $this->elapsed($start, $lastTick);
            $attempt = $exception === null
                ? RetryAttempt::returned($number, $elapsed, $value)
                : RetryAttempt::thrown($number, $elapsed, $exception);
            $retry = $policy->condition->shouldRetry($attempt);
            $elapsed = $this->elapsed($start, $lastTick);
            if (!$retry) {
                return new RetryReport($attempt, StopReason::ConditionDeclined, $elapsed);
            }
            if ($number === $policy->maxAttempts) {
                return new RetryReport($attempt, StopReason::AttemptsExhausted, $elapsed);
            }
            if (!$this->fits($budget, $elapsed, 0)) {
                return new RetryReport($attempt, StopReason::TimeBudgetExhausted, $elapsed);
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
            $elapsed = $this->elapsed($start, $lastTick);
            if (!$this->fits($budget, $elapsed, $delay)) {
                return new RetryReport($attempt, StopReason::TimeBudgetExhausted, $elapsed);
            }

            if ($beforeWait !== null) {
                // A notification must not grant write access to validated state.
                $beforeWait(...[$attempt, $delay]);
                $elapsed = $this->elapsed($start, $lastTick);
                if (!$this->fits($budget, $elapsed, $delay)) {
                    return new RetryReport($attempt, StopReason::TimeBudgetExhausted, $elapsed);
                }
            }
            if ($delay > 0) {
                $this->sleeper->sleep($delay);
            }
            $elapsed = $this->elapsed($start, $lastTick);
            if (!$this->fits($budget, $elapsed, 0)) {
                return new RetryReport($attempt, StopReason::TimeBudgetExhausted, $elapsed);
            }
            // Admission is committed at the last budget check. Preserve the last
            // outcome until then, but release our references before the next call.
            // Destructors may run here; their failures are not operation failures.
            unset($value, $exception, $attempt);
            ++$number;
        }
    }

    private function readTick(?int $previous = null): int
    {
        $tick = $this->clock->nowMilliseconds();
        if ($tick < 0 || ($previous !== null && $tick < $previous)) {
            throw new UnexpectedValueException('Monotonic clock returned an invalid tick.');
        }
        return $tick;
    }

    private function elapsed(int $start, int &$lastTick): int
    {
        $lastTick = $this->readTick($lastTick);
        return $lastTick - $start;
    }

    private function fits(?int $budget, int $elapsed, int $delay): bool
    {
        return $budget === null || ($elapsed < $budget && $delay < $budget - $elapsed);
    }
}
