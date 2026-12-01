<?php

declare(strict_types=1);

namespace Componenta\Retry\Tests;

use Componenta\Retry\{CallbackCondition, RetryAttempt, RetryExecutor, RetryPolicy, StopReason};
use LogicException;
use RuntimeException;
use WeakReference;

/** @return array<string, \Closure(): void> */
function lifecycleCases(): array
{
    return [
        'admitted retry releases previous unshared result before operation' => static function (): void {
            $time = new FakeTime(); $calls = 0; $active = false; $reference = null;
            $condition = new CallbackCondition(static function (RetryAttempt $attempt) use (&$reference): bool {
                if ($attempt->attemptNumber === 1) {
                    $reference = WeakReference::create($attempt->result);
                }
                return true;
            });
            $report = (new RetryExecutor($time, $time))->run(static function () use (&$active, &$calls, &$reference): object {
                if (++$calls > 1) {
                    if ($active || $reference->get() !== null) {
                        throw new LogicException('Previous operation still holds its lease.');
                    }
                    return new \stdClass();
                }
                return new class($active) {
                    private bool $active;
                    public function __construct(bool &$active) { $this->active = &$active; $this->active = true; }
                    public function __destruct() { $this->active = false; }
                };
            }, new RetryPolicy(2, new Backoff(0), $condition));
            same(2, $calls); same(StopReason::AttemptsExhausted, $report->reason);
            same(null, $report->lastAttempt->exception); same(false, $active);
            same(null, $reference->get()); same(true, $report->unwrap() instanceof \stdClass);
        },
        'admitted retry releases previous unshared exception before operation' => static function (): void {
            $time = new FakeTime(); $calls = 0; $reference = null;
            $condition = new CallbackCondition(static function (RetryAttempt $attempt) use (&$reference): bool {
                if ($attempt->attemptNumber === 1) {
                    $reference = WeakReference::create($attempt->exception);
                }
                return true;
            });
            $report = (new RetryExecutor($time, $time))->run(static function () use (&$calls, &$reference): int {
                if (++$calls === 1) { throw new RuntimeException(); }
                if ($reference->get() !== null) { throw new LogicException('Previous exception is still retained.'); }
                return 42;
            }, new RetryPolicy(2, new Backoff(0), $condition));
            same(42, $report->unwrap()); same(null, $reference->get()); same(2, $calls);
        },
        'denied retry preserves last result even after oversleep' => static function (): void {
            $time = new FakeTime(); $time->oversleep = 10; $reference = null; $calls = 0;
            $report = (new RetryExecutor($time, $time))->run(static function () use (&$reference, &$calls): object {
                ++$calls; $value = new \stdClass(); $reference = WeakReference::create($value); return $value;
            }, new RetryPolicy(2, new Backoff(1), new CallbackCondition(static fn() => true), 10));
            same(StopReason::TimeBudgetExhausted, $report->reason); same(1, $calls);
            same($reference->get(), $report->unwrap()); same(true, $report->unwrap() instanceof \stdClass);
        },
        'release does not destroy a result retained by a collaborator' => static function (): void {
            $time = new FakeTime(); $calls = 0; $retained = null;
            $condition = new CallbackCondition(static function (RetryAttempt $attempt) use (&$retained): bool {
                if ($attempt->attemptNumber === 1) { $retained = $attempt; }
                return true;
            });
            $report = (new RetryExecutor($time, $time))->run(static function () use (&$calls, &$retained): object {
                if (++$calls === 1) { return new \stdClass(); }
                return $retained->result;
            }, new RetryPolicy(2, new Backoff(0), $condition));
            same(2, $calls); same($retained->result, $report->unwrap());
            same(1, $retained->attemptNumber); same(2, $report->lastAttempt->attemptNumber);
        },
        'cleanup failure after admission propagates without classification' => static function (): void {
            $time = new FakeTime(); $calls = 0; $classified = 0; $failure = new LogicException('Cleanup failed.');
            $condition = new CallbackCondition(static function () use (&$classified): bool { ++$classified; return true; });
            $operation = static function () use (&$calls, $failure): object {
                ++$calls;
                return new class($failure) {
                    public function __construct(private LogicException $failure) {}
                    public function __destruct() { throw $this->failure; }
                };
            };
            $executor = new RetryExecutor($time, $time);
            same($failure, raises(LogicException::class, static fn() => $executor->run($operation,
                new RetryPolicy(3, new Backoff(0), $condition))));
            same(1, $calls); same(1, $classified);
        },
        'cleanup after admission belongs to the admitted attempt time' => static function (): void {
            $time = new FakeTime(); $calls = 0;
            $condition = new CallbackCondition(static fn(RetryAttempt $attempt): bool => $attempt->attemptNumber === 1);
            $report = (new RetryExecutor($time, $time))->run(static function () use ($time, &$calls): mixed {
                if (++$calls === 2) { return 42; }
                return new class($time) {
                    public function __construct(private FakeTime $time) {}
                    public function __destruct() { $this->time->now += 10; }
                };
            }, new RetryPolicy(3, new Backoff(0), $condition, 5));
            same(2, $calls); same(42, $report->unwrap()); same(StopReason::ConditionDeclined, $report->reason);
            same(10, $report->lastAttempt->elapsedMilliseconds); same(10, $report->elapsedMilliseconds);
        },
        'interleaved fiber calls keep independent attempt counts and budgets' => static function (): void {
            $time = new FakeTime(); $time->now = 100;
            $backoff = new Backoff(4); $executor = new RetryExecutor($time, $time);
            $policy = new RetryPolicy(2, $backoff, new CallbackCondition(static fn() => true), 10);
            $aCalls = 0; $bCalls = 0;
            $first = new \Fiber(static function () use ($time, $executor, $policy, &$aCalls) {
                return $executor->run(static function () use ($time, &$aCalls): string {
                    $time->now += 2;
                    return 'a' . ++$aCalls;
                }, $policy, static function (RetryAttempt $attempt, int $delay): void {
                    \Fiber::suspend([$attempt->attemptNumber, $attempt->elapsedMilliseconds, $delay]);
                });
            });
            same([1, 2, 4], $first->start());
            same(true, $first->isSuspended());
            same(102, $time->now);
            $second = new \Fiber(static function () use ($time, $executor, $policy, &$bCalls) {
                return $executor->run(static function () use ($time, &$bCalls): string {
                    ++$time->now;
                    return 'b' . ++$bCalls;
                }, $policy);
            });
            $second->start();
            same(true, $second->isTerminated());
            $b = $second->getReturn();
            same('b2', $b->unwrap()); same(2, $b->lastAttempt->attemptNumber);
            same(6, $b->elapsedMilliseconds); same(StopReason::AttemptsExhausted, $b->reason);
            same(108, $time->now);
            $first->resume();
            same(true, $first->isTerminated());
            $a = $first->getReturn();
            same('a1', $a->unwrap()); same(1, $a->lastAttempt->attemptNumber);
            same(2, $a->lastAttempt->elapsedMilliseconds); same(8, $a->elapsedMilliseconds);
            same(StopReason::TimeBudgetExhausted, $a->reason);
            same(1, $aCalls); same(2, $bCalls); same([4], $time->sleeps);
            same([1, 1], $backoff->ordinals);
        },
    ];
}
