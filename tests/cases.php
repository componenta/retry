<?php

declare(strict_types=1);

namespace Componenta\Retry\Tests;

use Componenta\Backoff\BackoffInterface;
use Componenta\Backoff\FixedBackoff;
use Componenta\Clock\{MonotonicClockInterface, SleeperInterface};
use Componenta\Retry\{CallbackCondition, RetryAttempt, RetryExecutor, RetryOnException, RetryPolicy, StopReason};
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

require_once __DIR__ . '/edge-cases.php';
require_once __DIR__ . '/clock-cases.php';
require_once __DIR__ . '/lifecycle-cases.php';
require_once __DIR__ . '/timeline-cases.php';
require_once __DIR__ . '/callback-cases.php';
require_once __DIR__ . '/contract-boundaries.php';

/** Preserve test assertion failures even when a tested callback catches Throwable. */
final class ContractAssertions
{
    private static ?Throwable $failure = null;

    /** @param \Closure(): void $case */
    public static function run(\Closure $case): void
    {
        $previous = self::$failure;
        self::$failure = null;
        try {
            $case();
            self::rethrowFailure();
        } catch (Throwable $error) {
            throw self::$failure ?? $error;
        } finally {
            self::$failure = $previous;
        }
    }

    public static function fail(Throwable $error): never
    {
        self::$failure ??= $error;
        throw $error;
    }

    public static function rethrowFailure(): void
    {
        if (self::$failure !== null) {
            throw self::$failure;
        }
    }
}

function same(mixed $expected, mixed $actual): void
{
    try {
        if (class_exists(\PHPUnit\Framework\Assert::class)) {
            \PHPUnit\Framework\Assert::assertSame($expected, $actual);
            return;
        }
        if ($expected !== $actual) {
            throw new \AssertionError('Unexpected value: ' . var_export($actual, true));
        }
    } catch (Throwable $error) {
        ContractAssertions::fail($error);
    }
}

function raises(string $class, callable $call): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        // PHPUnit assertions can themselves be RuntimeExceptions. They must
        // never satisfy an expected exception from the library under test.
        ContractAssertions::rethrowFailure();
        if (!$e instanceof $class) {
            ContractAssertions::fail($e);
        }
        same(true, $e instanceof $class);
        return $e;
    }
    ContractAssertions::rethrowFailure();
    ContractAssertions::fail(new \AssertionError('Expected ' . $class));
}

/** The finite test schedules must never depend on the mutation runner timeout. */
final class BoundedClock implements MonotonicClockInterface
{
    private int $reads = 0;

    public function __construct(private MonotonicClockInterface $source) {}

    public function nowNanoseconds(): int|float
    {
        if (++$this->reads > 256) {
            ContractAssertions::fail(new \AssertionError('The finite retry scenario did not terminate.'));
        }
        return $this->source->nowNanoseconds();
    }
}

final class FakeTime implements MonotonicClockInterface, SleeperInterface
{
    public int $now = 0;
    public int $oversleep = 0;
    /** @var list<int> */
    public array $sleeps = [];

    private int $reads = 0;

    public function nowNanoseconds(): int|float
    {
        if (++$this->reads > 256) {
            ContractAssertions::fail(new \AssertionError('The finite retry scenario did not terminate.'));
        }
        return $this->now * 1_000_000;
    }
    public function sleepMicroseconds(int $microseconds): void
    {
        if ($microseconds <= 0 || count($this->sleeps) >= 64) {
            ContractAssertions::fail(new \AssertionError('An unexpected wait cannot advance this finite schedule.'));
        }
        same(0, $microseconds % 1000);
        $milliseconds = intdiv($microseconds, 1000);
        $this->sleeps[] = $milliseconds;
        $this->now += $milliseconds + $this->oversleep;
    }
}

final class Backoff implements BackoffInterface
{
    /** @var list<int> */
    public array $ordinals = [];
    public function __construct(public int $delay = 10) {}
    public function delayFor(int $retryOrdinal): int
    {
        if (count($this->ordinals) >= 64) {
            ContractAssertions::fail(new \AssertionError('Unexpected additional retry scheduling.'));
        }
        $this->ordinals[] = $retryOrdinal;
        return $this->delay;
    }
}

/** @param array<string, \Closure(): void> ...$groups
 * @return array<string, \Closure(): void>
 */
function mergeCases(array ...$groups): array
{
    $merged = [];
    foreach ($groups as $group) {
        foreach ($group as $name => $case) {
            if (array_key_exists($name, $merged)) {
                throw new LogicException('Duplicate contract case: ' . $name);
            }
            $merged[$name] = $case;
        }
    }
    if ($merged === []) {
        throw new LogicException('No contract cases registered.');
    }
    return $merged;
}

/** @return array<string, \Closure(): void> */
function cases(): array
{
    $base = [
        'shared clock and interruptible sleeper enforce the entire retry delay' => static function (): void {
            $clock = new \Componenta\Clock\ManualMonotonicClock(123);
            $sleeper = new class($clock) implements \Componenta\Clock\SleeperInterface {
                public array $requests = [];
                public function __construct(private \Componenta\Clock\ManualMonotonicClock $clock) {}
                public function sleepMicroseconds(int $microseconds): void
                {
                    $this->requests[] = $microseconds;
                    if (count($this->requests) === 1) {
                        $this->clock->advance(1_000_500);
                        return;
                    }
                    $this->clock->advance($microseconds * 1000);
                }
            };
            $starts = [];
            $report = (new RetryExecutor($sleeper, new BoundedClock($clock)))->run(
                static function () use ($clock, &$starts): int {
                    $starts[] = $clock->nowNanoseconds();
                    return count($starts);
                },
                new RetryPolicy(2, new FixedBackoff(3), new CallbackCondition(static fn(RetryAttempt $attempt): bool => $attempt->attemptNumber === 1)),
            );
            same([3_000, 2_000], $sleeper->requests);
            same([123, 3_000_623], $starts);
            same(2, $report->unwrap());
            same(3, $report->elapsedMilliseconds);
        },
        'test runner rejects duplicate and empty case groups' => static function (): void {
            $case = static function (): void {};
            same(['first' => $case, 'second' => $case], mergeCases(['first' => $case], ['second' => $case]));
            same('Duplicate contract case: first', raises(LogicException::class,
                static fn() => mergeCases(['first' => $case], ['first' => $case]))->getMessage());
            same('No contract cases registered.', raises(LogicException::class, static fn() => mergeCases())->getMessage());
        },
        'assertion failures cannot satisfy expected exceptions' => static function (): void {
            foreach ([Throwable::class, RuntimeException::class] as $expected) {
                $reached = false; $original = null;
                $caught = raises(Throwable::class, static function () use ($expected, &$reached, &$original): void {
                    ContractAssertions::run(static function () use ($expected, &$reached, &$original): void {
                        raises($expected, static function () use (&$original): void {
                            try { same(1, 2); } catch (Throwable $error) { $original = $error; throw $error; }
                        });
                        $reached = true;
                    });
                });
                same(false, $reached); same($original, $caught);
            }
        },
        'assertion failures survive retry recovery and do not leak across cases' => static function (): void {
            $time = new FakeTime(); $calls = 0; $report = null; $original = null;
            $caught = raises(Throwable::class, static function () use ($time, &$calls, &$report, &$original): void {
                ContractAssertions::run(static function () use ($time, &$calls, &$report, &$original): void {
                    $report = (new RetryExecutor($time, $time))->run(static function () use (&$calls, &$original): string {
                        if (++$calls === 1) {
                            try { same(1, 2); } catch (Throwable $error) { $original = $error; throw $error; }
                        }
                        return 'recovered';
                    }, new RetryPolicy(2, new Backoff(0), new RetryOnException(Throwable::class)));
                });
            });
            same($original, $caught); same(2, $calls); same('recovered', $report->unwrap());
            ContractAssertions::run(static fn() => same(1, 1));
        },
        'caught missing-exception assertions and later errors cannot mask the first failure' => static function (): void {
            $original = null;
            $caught = raises(Throwable::class, static function () use (&$original): void {
                ContractAssertions::run(static function () use (&$original): void {
                    try { raises(RuntimeException::class, static fn() => null); }
                    catch (Throwable $error) { $original = $error; }
                    throw new LogicException('later error');
                });
            });
            same(true, $original instanceof \AssertionError); same($original, $caught);
            ContractAssertions::run(static fn() => same(null, null));
        },
        'unexpected exception types remain assertion failures after retry recovery' => static function (): void {
            $time = new FakeTime(); $calls = 0; $report = null;
            $unexpected = new RuntimeException('Unexpected exception type.');
            $caught = raises(Throwable::class, static function () use ($time, &$calls, &$report, $unexpected): void {
                ContractAssertions::run(static function () use ($time, &$calls, &$report, $unexpected): void {
                    $report = (new RetryExecutor($time, $time))->run(static function () use (&$calls, $unexpected): string {
                        if (++$calls === 1) {
                            raises(LogicException::class, static fn() => throw $unexpected);
                        }
                        return 'recovered';
                    }, new RetryPolicy(2, new Backoff(0), new RetryOnException(Throwable::class)));
                });
            });
            same($unexpected, $caught); same(2, $calls); same('recovered', $report->unwrap());
            ContractAssertions::run(static fn() => same(1, 1));
        },
        'first success and exact result identity' => static function (): void {
            $time = new FakeTime(); $backoff = new Backoff();
            $value = new RuntimeException('returned, not thrown');
            $retry = new RetryExecutor($time, $time);
            $policy = new RetryPolicy(3, $backoff, new RetryOnException(RuntimeException::class));
            foreach ([$value, null, false, 0, ''] as $result) {
                same($result, $retry->execute(static fn() => $result, $policy));
            }
            same([], $time->sleeps); same([], $backoff->ordinals);
        },
        'transient recovery with one-based ordinals' => static function (): void {
            $time = new FakeTime(); $backoff = new Backoff(); $calls = 0;
            $retry = new RetryExecutor($time, $time);
            $policy = new RetryPolicy(3, $backoff, new RetryOnException(RuntimeException::class));
            $report = $retry->run(static function () use (&$calls): string {
                if (++$calls < 3) { throw new RuntimeException(); }
                return 'ok';
            }, $policy);
            same('ok', $report->unwrap()); same(3, $calls);
            same(3, $report->lastAttempt->attemptNumber);
            same(20, $report->elapsedMilliseconds); same(StopReason::ConditionDeclined, $report->reason);
            same([1, 2], $backoff->ordinals); same([10, 10], $time->sleeps);
        },
        'exhaustion preserves exception and makes no final delay' => static function (): void {
            $time = new FakeTime(); $backoff = new Backoff(); $error = new RuntimeException();
            $retry = new RetryExecutor($time, $time);
            $policy = new RetryPolicy(2, $backoff, new RetryOnException(RuntimeException::class));
            $report = $retry->run(static fn() => throw $error, $policy);
            same(StopReason::AttemptsExhausted, $report->reason);
            same($error, $report->lastAttempt->exception);
            same($error, raises(RuntimeException::class, $report->unwrap(...)));
            same([1], $backoff->ordinals); same([10], $time->sleeps);
        },
        'nonretryable throwable propagates unchanged' => static function (): void {
            $time = new FakeTime(); $backoff = new Backoff(); $error = new \TypeError();
            $retry = new RetryExecutor($time, $time);
            $policy = new RetryPolicy(3, $backoff, new RetryOnException(RuntimeException::class));
            same($error, raises(\TypeError::class, static fn() => $retry->execute(static fn() => throw $error, $policy)));
            same([], $backoff->ordinals); same([], $time->sleeps);
        },
        'result exhaustion is distinguishable and zero wait is skipped' => static function (): void {
            $time = new FakeTime(); $backoff = new Backoff(0); $calls = 0; $classified = 0;
            $condition = new CallbackCondition(static function (RetryAttempt $attempt) use (&$classified): bool {
                ++$classified; return $attempt->exception === null && $attempt->result === false;
            });
            $report = (new RetryExecutor($time, $time))->run(static function () use (&$calls): bool {
                ++$calls; return false;
            }, new RetryPolicy(3, $backoff, $condition));
            same(false, $report->unwrap()); same(StopReason::AttemptsExhausted, $report->reason);
            same(3, $calls); same(3, $classified); same([1, 2], $backoff->ordinals); same([], $time->sleeps);
        },
        'deadline equality forbids sleep' => static function (): void {
            $time = new FakeTime(); $backoff = new Backoff(10);
            $report = (new RetryExecutor($time, $time))->run(static fn() => false,
                new RetryPolicy(3, $backoff, new CallbackCondition(static fn() => true), 10));
            same(StopReason::TimeBudgetExhausted, $report->reason); same(1, $report->lastAttempt->attemptNumber);
            same([1], $backoff->ordinals); same([], $time->sleeps);
        },
        'operation time consumes budget but late success is accepted' => static function (): void {
            $time = new FakeTime(); $backoff = new Backoff(0); $retry = new RetryExecutor($time, $time);
            $report = $retry->run(static function () use ($time): bool { $time->now += 10; return false; },
                new RetryPolicy(3, $backoff, new CallbackCondition(static fn() => true), 10));
            same(StopReason::TimeBudgetExhausted, $report->reason); same([], $backoff->ordinals);
            $report = $retry->run(static function () use ($time): int { $time->now += 20; return 42; },
                new RetryPolicy(3, $backoff, new CallbackCondition(static fn() => false), 10));
            same(42, $report->unwrap()); same(StopReason::ConditionDeclined, $report->reason); same(20, $report->elapsedMilliseconds);
        },
        'contextual minimum is not shortened' => static function (): void {
            $time = new FakeTime(); $backoff = new Backoff(1); $events = [];
            $report = (new RetryExecutor($time, $time))->run(static fn() => false,
                new RetryPolicy(2, $backoff, new CallbackCondition(static fn() => true), 30, static fn() => 20),
                static function (RetryAttempt $attempt, int $delay) use (&$events): void { $events[] = [$attempt->attemptNumber, $delay]; });
            same([[1, 20]], $events); same([20], $time->sleeps); same(StopReason::AttemptsExhausted, $report->reason);
        },
        'hook time rechecked before sleep' => static function (): void {
            $time = new FakeTime(); $backoff = new Backoff(5);
            $report = (new RetryExecutor($time, $time))->run(static fn() => false,
                new RetryPolicy(2, $backoff, new CallbackCondition(static fn() => true), 10),
                static function () use ($time): void { $time->now += 5; });
            same(StopReason::TimeBudgetExhausted, $report->reason); same([], $time->sleeps);
        },
        'oversleep cannot start another attempt' => static function (): void {
            $time = new FakeTime(); $time->oversleep = 6;
            $report = (new RetryExecutor($time, $time))->run(static fn() => false,
                new RetryPolicy(3, new Backoff(5), new CallbackCondition(static fn() => true), 10));
            same(StopReason::TimeBudgetExhausted, $report->reason); same(1, $report->lastAttempt->attemptNumber);
            same([5], $time->sleeps); same(11, $report->elapsedMilliseconds);
        },
        'clock must not go backwards' => static function (): void {
            $time = new FakeTime(); $time->now = 10;
            raises(RuntimeException::class, static fn() => (new RetryExecutor($time, $time))->run(
                static function () use ($time): bool { $time->now = 9; return false; },
                new RetryPolicy(2, new Backoff(), new CallbackCondition(static fn() => true))));
        },
        'collaborator exception is never treated as operation failure' => static function (): void {
            $time = new FakeTime(); $calls = 0; $failure = new LogicException();
            $retry = new RetryExecutor($time, $time);
            $policy = new RetryPolicy(4, new Backoff(), new CallbackCondition(static fn() => throw $failure));
            $operation = static function () use (&$calls): bool { ++$calls; return false; };
            same($failure, raises(LogicException::class, static fn() => $retry->run($operation, $policy))); same(1, $calls);
        },
        'invalid options and malformed collaborator outputs' => static function (): void {
            $time = new FakeTime(); $backoff = new Backoff(-1); $condition = new CallbackCondition(static fn() => true);
            raises(InvalidArgumentException::class, static fn() => new RetryPolicy(0, $backoff, $condition));
            raises(InvalidArgumentException::class, static fn() => new RetryPolicy(1, $backoff, $condition, 0));
            raises(InvalidArgumentException::class, static fn() => new RetryOnException(\stdClass::class));
            $retry = new RetryExecutor($time, $time);
            raises(UnexpectedValueException::class, static fn() => $retry->run(static fn() => false, new RetryPolicy(2, $backoff, $condition)));
            raises(UnexpectedValueException::class, static fn() => $retry->run(static fn() => false,
                new RetryPolicy(2, new Backoff(), new CallbackCondition(static fn() => 1))));
            raises(UnexpectedValueException::class, static fn() => $retry->run(static fn() => false,
                new RetryPolicy(2, new Backoff(), $condition, null, static fn() => -1)));
            same([], $time->sleeps);
        },
        'maximum delay arithmetic stays integral' => static function (): void {
            $time = new FakeTime(); $time->now = intdiv(PHP_INT_MAX, 1_000_000) - 100;
            $report = (new RetryExecutor($time, $time))->run(static fn() => false,
                new RetryPolicy(PHP_INT_MAX, new Backoff(PHP_INT_MAX), new CallbackCondition(static fn() => true), PHP_INT_MAX));
            same(StopReason::TimeBudgetExhausted, $report->reason); same([], $time->sleeps);
        },
        'maximum attempts wins over deadline and no hook is invoked' => static function (): void {
            $time = new FakeTime(); $backoff = new Backoff(); $calls = 0;
            $report = (new RetryExecutor($time, $time))->run(static function () use ($time, &$calls): bool {
                ++$calls; $time->now += 50; return false;
            }, new RetryPolicy(1, $backoff, new CallbackCondition(static fn() => true), 1),
                static fn() => throw new LogicException('Unexpected hook'));
            same(1, $calls); same(StopReason::AttemptsExhausted, $report->reason);
            same([], $backoff->ordinals); same([], $time->sleeps);
        },
        'fixed backoff integration and smaller minimum delay' => static function (): void {
            $time = new FakeTime(); $events = [];
            $report = (new RetryExecutor($time, $time))->run(static fn() => false,
                new RetryPolicy(3, new FixedBackoff(7), new CallbackCondition(static fn() => true), 20, static fn() => 3),
                static function (RetryAttempt $attempt, int $delay) use (&$events): void { $events[] = [$attempt->attemptNumber, $delay]; });
            same([[1, 7], [2, 7]], $events); same([7, 7], $time->sleeps);
            same(StopReason::AttemptsExhausted, $report->reason);
        },
        'classification and delay calculation consume budget' => static function (): void {
            $time = new FakeTime(); $backoff = new Backoff(5);
            $report = (new RetryExecutor($time, $time))->run(static fn() => false,
                new RetryPolicy(2, $backoff, new CallbackCondition(static function () use ($time): bool { $time->now += 10; return true; }), 10));
            same([], $backoff->ordinals); same(StopReason::TimeBudgetExhausted, $report->reason);
            $report = (new RetryExecutor($time, $time))->run(static fn() => false,
                new RetryPolicy(2, $backoff, new CallbackCondition(static fn() => true), 10,
                    static function () use ($time): int { $time->now += 5; return 0; }));
            same([], $time->sleeps); same(StopReason::TimeBudgetExhausted, $report->reason);
        },
        'backoff and hook and sleeper errors preserve identity' => static function (): void {
            $time = new FakeTime(); $failure = new LogicException(); $condition = new CallbackCondition(static fn() => true);
            $brokenBackoff = new class($failure) implements BackoffInterface {
                public function __construct(private Throwable $failure) {}
                public function delayFor(int $retryOrdinal): int { throw $this->failure; }
            };
            $retry = new RetryExecutor($time, $time); $calls = 0;
            $op = static function () use (&$calls): bool { ++$calls; return false; };
            same($failure, raises(LogicException::class, static fn() => $retry->run($op, new RetryPolicy(3, $brokenBackoff, $condition))));
            same($failure, raises(LogicException::class, static fn() => $retry->run($op, new RetryPolicy(3, new Backoff(), $condition), static fn() => throw $failure)));
            $sleeper = new class($failure) implements SleeperInterface {
                public function __construct(private Throwable $failure) {}
                public function sleepMicroseconds(int $microseconds): void { throw $this->failure; }
            };
            same($failure, raises(LogicException::class, static fn() => (new RetryExecutor($sleeper, $time))->run($op, new RetryPolicy(3, new Backoff(), $condition))));
            same(3, $calls); same([], $time->sleeps);
        },
        'invalid snapshots and noninteger delay floor' => static function (): void {
            $time = new FakeTime(); $condition = new CallbackCondition(static fn() => true);
            raises(InvalidArgumentException::class, static fn() => RetryAttempt::returned(0, 0, null));
            raises(InvalidArgumentException::class, static fn() => RetryAttempt::thrown(1, -1, new RuntimeException()));
            raises(InvalidArgumentException::class, static fn() => new \Componenta\Retry\RetryReport(RetryAttempt::returned(1, 5, null), StopReason::ConditionDeclined, 4));
            raises(UnexpectedValueException::class, static fn() => (new RetryExecutor($time, $time))->run(static fn() => false,
                new RetryPolicy(2, new Backoff(), $condition, null, static fn() => '2')));
            $time->now = -1;
            raises(RuntimeException::class, static fn() => (new RetryExecutor($time, $time))->run(static fn() => throw new LogicException(),
                new RetryPolicy(2, new Backoff(), $condition)));
        },
        'exception type matching and zero delay observer' => static function (): void {
            $condition = new RetryOnException(InvalidArgumentException::class, RuntimeException::class);
            same(true, $condition->shouldRetry(RetryAttempt::thrown(1, 0, new \OverflowException())));
            same(false, $condition->shouldRetry(RetryAttempt::thrown(1, 0, new \TypeError())));
            same(true, $condition->shouldRetry(RetryAttempt::thrown(1, 0, new InvalidArgumentException())));
            $time = new FakeTime(); $events = [];
            $report = (new RetryExecutor($time, $time))->run(static fn() => false,
                new RetryPolicy(2, new Backoff(0), new CallbackCondition(static fn() => true)),
                static function (RetryAttempt $attempt, int $delay) use (&$events): void { $events[] = [$attempt->attemptNumber, $delay]; });
            same([[1, 0]], $events); same([], $time->sleeps); same(2, $report->lastAttempt->attemptNumber);
        },
        'reentrant calls have independent counters' => static function (): void {
            $time = new FakeTime(); $retry = new RetryExecutor($time, $time); $backoff = new Backoff(0);
            $policy = new RetryPolicy(2, $backoff, new CallbackCondition(static fn(RetryAttempt $attempt) => $attempt->result === false));
            $outer = $retry->run(static function () use ($retry, $policy): bool {
                $inner = $retry->run(static fn() => false, $policy);
                same(2, $inner->lastAttempt->attemptNumber); return false;
            }, $policy);
            same(2, $outer->lastAttempt->attemptNumber); same([1, 1, 1], $backoff->ordinals);
        },
    ];
    $merged = mergeCases(clockCases(), edgeCases(), lifecycleCases(), timelineCases(), callbackCases(), boundaryCases(), $base);
    foreach ($merged as $name => $case) {
        $merged[$name] = static fn() => ContractAssertions::run($case);
    }
    return $merged;
}
