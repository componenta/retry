<?php

declare(strict_types=1);

namespace Componenta\Retry\Tests;

use Componenta\Backoff\BackoffInterface;
use Componenta\Retry\{CallbackCondition, RetryAttempt, RetryExecutor, RetryPolicy, StopReason};
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/** @return array<string, \Closure(): void> */
function timelineCases(): array
{
    return [
        'variable cost schedules agree with an independent absolute timeline' => static function (): void {
            $random = new Randomizer(new Mt19937(0x5EED));
            $terminalCheckpoints = [];
            for ($sample = 0; $sample < 2500; ++$sample) {
                $limit = $random->getInt(1, 5);
                $acceptAt = $random->getInt(1, $limit + 1);
                $budget = $sample % 9 === 0 ? null : $random->getInt(1, 45);
                // Offsets near the integer maximum exercise subtraction, not addition of a deadline.
                $origin = $sample % 7 === 0 ? intdiv(PHP_INT_MAX, 1_000_000) - 1000 : $random->getInt(0, 1000);
                $schedule = [];
                $timeline = [];
                $start = 0;
                for ($i = 1; $i <= $limit; ++$i) {
                    $cost = [];
                    foreach (['work', 'classify', 'backoff', 'floor', 'hook', 'oversleep', 'base', 'minimum'] as $name) {
                        $cost[$name] = $random->getInt(0, 5);
                    }
                    $cost['value'] = $i % 3 === 0 ? new RuntimeException("$sample:$i") : ($i % 2 === 0 ? null : false);
                    $schedule[$i] = $cost;
                    $end = $start + $cost['work'];
                    $classified = $end + $cost['classify'];
                    $afterBackoff = $classified + $cost['backoff'];
                    $afterFloor = $afterBackoff + $cost['floor'];
                    $afterHook = $afterFloor + $cost['hook'];
                    $delay = max($cost['base'], $cost['minimum']);
                    $next = $afterHook + ($delay > 0 ? $delay + $cost['oversleep'] : 0);
                    $timeline[$i] = [$start, $end, $classified, $afterBackoff, $afterFloor, $afterHook, $delay, $next];
                    $start = $next;
                }

                // Construct a complete hypothetical event trace first. Choose the first
                // terminal checkpoint; do not model the executor's iterative branches.
                $expected = [];
                $last = null;
                $expectedReason = null;
                $elapsed = null;
                foreach ($timeline as $i => [$start, $end, $classified, $afterBackoff, $afterFloor, $afterHook, $delay, $next]) {
                    $value = $schedule[$i]['value'];
                    $exception = $value instanceof RuntimeException ? $value : null;
                    $events = [
                        ['operation', $i, $start],
                        ['condition', $i, $end, $end, $exception === null ? $value : null, $exception],
                        ['backoff', $i, $classified],
                        ['floor', $i, $afterBackoff],
                        ['hook', $i, $afterFloor, $delay],
                    ];
                    if ($delay > 0) { $events[] = ['sleep', $delay]; }
                    $terminal = match (true) {
                        $i === $acceptAt => [2, StopReason::ConditionDeclined, $classified],
                        $i === $limit => [2, StopReason::AttemptsExhausted, $classified],
                        $budget !== null && $classified >= $budget => [2, StopReason::TimeBudgetExhausted, $classified],
                        $budget !== null && $afterFloor + $delay >= $budget => [4, StopReason::TimeBudgetExhausted, $afterFloor],
                        $budget !== null && $afterHook + $delay >= $budget => [5, StopReason::TimeBudgetExhausted, $afterHook],
                        $budget !== null && $next >= $budget => [count($events), StopReason::TimeBudgetExhausted, $next],
                        default => null,
                    };
                    if ($terminal !== null) {
                        [$length, $expectedReason, $elapsed] = $terminal;
                        $terminalCheckpoints[$length . ":" . $expectedReason->name] = true;
                        array_push($expected, ...array_slice($events, 0, $length));
                        $last = [$i, $end, $exception === null ? $value : null, $exception];
                        break;
                    }
                    array_push($expected, ...$events);
                }

                $time = new FakeTime(); $time->now = $origin;
                $trace = new \ArrayObject(); $calls = 0;
                $backoff = new class($time, $origin, $schedule, $trace) implements BackoffInterface {
                    public function __construct(private FakeTime $time, private int $origin, private array $schedule, private \ArrayObject $trace) {}
                    public function delayFor(int $retryOrdinal): int {
                        $this->trace[] = ['backoff', $retryOrdinal, $this->time->now - $this->origin];
                        $this->time->now += $this->schedule[$retryOrdinal]['backoff'];
                        return $this->schedule[$retryOrdinal]['base'];
                    }
                };
                $sleeper = new class($time, $trace) implements \Componenta\Clock\SleeperInterface {
                    public function __construct(private FakeTime $time, private \ArrayObject $trace) {}
                    public function sleepMicroseconds(int $microseconds): void {
                        same(0, $microseconds % 1000);
                        $this->trace[] = ['sleep', intdiv($microseconds, 1000)];
                        $this->time->sleepMicroseconds($microseconds);
                    }
                };
                $condition = new CallbackCondition(static function (RetryAttempt $attempt) use ($time, $origin, $schedule, $acceptAt, $trace): bool {
                    $i = $attempt->attemptNumber;
                    $trace[] = ['condition', $i, $time->now - $origin, $attempt->elapsedMilliseconds, $attempt->result, $attempt->exception];
                    $time->now += $schedule[$i]['classify'];
                    return $i !== $acceptAt;
                });
                $policy = new RetryPolicy($limit, $backoff, $condition, $budget,
                    static function (RetryAttempt $attempt) use ($time, $origin, $schedule, $trace): int {
                        $i = $attempt->attemptNumber;
                        $trace[] = ['floor', $i, $time->now - $origin];
                        $time->now += $schedule[$i]['floor'];
                        return $schedule[$i]['minimum'];
                    });
                $report = (new RetryExecutor($sleeper, $time))->run(
                    static function () use ($time, $origin, $schedule, &$calls, $trace): mixed {
                        $i = ++$calls;
                        $trace[] = ['operation', $i, $time->now - $origin];
                        $time->now += $schedule[$i]['work'];
                        $value = $schedule[$i]['value'];
                        if ($value instanceof RuntimeException) { throw $value; }
                        return $value;
                    }, $policy,
                    static function (RetryAttempt $attempt, int $delay) use ($time, $origin, $schedule, $trace): void {
                        $i = $attempt->attemptNumber;
                        $trace[] = ['hook', $i, $time->now - $origin, $delay];
                        $time->now += $schedule[$i]['hook'];
                        $time->oversleep = $schedule[$i]['oversleep'];
                    });
                same($expected, $trace->getArrayCopy());
                same($expectedReason, $report->reason);
                same($elapsed, $report->elapsedMilliseconds);
                same($last, [$report->lastAttempt->attemptNumber, $report->lastAttempt->elapsedMilliseconds,
                    $report->lastAttempt->result, $report->lastAttempt->exception]);
                same($last[0], $calls);
                if ($last[3] !== null) {
                    same($last[3], raises(RuntimeException::class, $report->unwrap(...)));
                } else {
                    same($last[2], $report->unwrap());
                }
            }
            // Make the deterministic corpus prove it exercises every terminal phase.
            foreach (['2:ConditionDeclined', '2:AttemptsExhausted', '2:TimeBudgetExhausted',
                '4:TimeBudgetExhausted', '5:TimeBudgetExhausted', '6:TimeBudgetExhausted'] as $checkpoint) {
                same(true, isset($terminalCheckpoints[$checkpoint]));
            }
        },
    ];
}
