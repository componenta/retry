# Componenta Retry

A small, synchronous retry executor for PHP 8.4+ (64-bit). It composes with [Componenta Backoff](https://github.com/componenta/backoff) instead of implementing another delay algorithm. It also uses [Componenta Clock](https://github.com/componenta/clock) for monotonic time and interruptible waiting. There is no framework, DI, HTTP client, queue, or persistence dependency.

## Installation

```sh
composer require componenta/retry
```

Requires Backoff 1.x and Clock ^2.1. The latter is a provisional unpublished dependency on this branch.

## Usage

```php
use Componenta\Backoff\ExponentialBackoff;
use Componenta\Backoff\FullJitter;
use Componenta\Backoff\JitteredBackoff;
use Componenta\Retry\RetryExecutor;
use Componenta\Retry\RetryOnException;
use Componenta\Retry\RetryPolicy;

$policy = new RetryPolicy(
    maxAttempts: 4,
    backoff: new JitteredBackoff(new ExponentialBackoff(100, 2_000), new FullJitter(), 2_000),
    condition: new RetryOnException(TransientException::class),
    maxElapsedMilliseconds: 5_000,
);

$result = (new RetryExecutor())->execute(fn () => $client->fetch(), $policy);
```

`TransientException` and `$client` are application-defined. An explicit exception allowlist is required; the library never silently configures universal retry. `maxAttempts` includes the initial attempt. All delays are nonnegative integer milliseconds, and the first retry uses backoff ordinal 1.

### Result-based retries and reports

```php
use Componenta\Backoff\FixedBackoff;
use Componenta\Retry\CallbackCondition;
use Componenta\Retry\RetryAttempt;
use Componenta\Retry\RetryExecutor;
use Componenta\Retry\RetryPolicy;
use Componenta\Retry\StopReason;

$policy = new RetryPolicy(
    maxAttempts: 3,
    backoff: new FixedBackoff(100),
    condition: new CallbackCondition(
        static fn (RetryAttempt $attempt): bool =>
            $attempt->exception === null && $attempt->result === false,
    ),
    maxElapsedMilliseconds: 500,
);

$report = (new RetryExecutor())->run(fn () => $service->poll(), $policy);
if ($report->reason !== StopReason::ConditionDeclined) {
    // The condition still requested a retry, but a limit prevented it.
}
$result = $report->unwrap();
```

`run()` reports the final operation outcome and stop reason. `execute()` is equivalent to `run(...)->unwrap()`. A final returned value is returned unchanged even when the policy still requests retry. A final thrown object is rethrown unchanged by `unwrap()`; `run()` exposes it in the report. A returned `Throwable` is still an ordinary value. `null`, `false`, `0` and empty strings have no implicit failure semantics.

## Public API

| Contract | Responsibility |
| --- | --- |
| `RetryExecutor::execute(callable, RetryPolicy, ?callable): mixed` | Execute a zero-argument operation and unwrap the final outcome. |
| `RetryExecutor::run(callable, RetryPolicy, ?callable): RetryReport` | Execute and return final outcome and stop reason. |
| `RetryPolicy(int, BackoffInterface, RetryConditionInterface, ?int, ?callable)` | Immutable attempt count, backoff, classifier, optional positive elapsed budget and contextual minimum delay. |
| `RetryConditionInterface::shouldRetry(RetryAttempt): bool` | Decide whether another attempt is desired. |
| `RetryOnException(string, string...)` | Match explicitly configured Throwable types including subtypes. |
| `CallbackCondition(callable)` | Classify returned values and thrown exceptions using an application predicate. |
| `RetryAttempt` | Readonly attempt number, elapsed milliseconds, result, nullable exception; `unwrap()` preserves outcome. |
| `RetryReport` | Readonly final attempt, reason and total observed elapsed milliseconds. |
| `Componenta\Clock\SleeperInterface` | Interruptible microsecond wait; the executor remeasures the remaining delay. |
| `Componenta\Clock\MonotonicClockInterface` | Shared monotonic nanosecond readings; the executor reports elapsed whole milliseconds. |

Optional `minimumDelay(RetryAttempt): int` is a delay floor: the executor uses the greater of the Backoff value and the floor. HTTP-specific Retry-After parsing and replayability checks belong in the adapter. The optional `beforeWait(RetryAttempt, int): void` hook is invoked only for a candidate that fits the current limits, including zero delay. The budget is checked again afterward, so the hook does not guarantee another invocation. Zero delay skips the sleeper. Callback parameters are observational inputs, not writable aliases to executor state: reassigning a by-reference attempt or delay parameter (including through a retained reference) cannot change the approved delay or substitute the reported outcome. Payload objects remain shared; callbacks may intentionally mutate them. Exceptions raised by callbacks, delay strategies, clock or sleeper propagate immediately; they are never classified as operation failures.

### Limits and timing

- The first operation always runs once. `maxAttempts >= 1` is mandatory; an optional elapsed budget must be positive.
- Classify each operation outcome exactly once, including the last. Declined outcomes terminate before evaluating limits. If both count and time are exhausted, the attempt-count stop reason takes precedence.
- Time includes completed work, classification, strategy evaluation, hook time and waiting, measured from the actual monotonic origin, reported in whole elapsed milliseconds. A candidate delay equal to or above remaining budget is rejected without waiting. The delay is not shortened. Oversleep may also prevent the next invocation.
- This is a retry-admission budget, **not an execution timeout**. It cannot interrupt running operations, callbacks or sleep. Configure per-operation I/O timeouts at the appropriate boundary. Accepted results may arrive after the budget expires.
- Negative custom delays, malformed predicate/floor results and negative, nonfinite or backward clock ticks are rejected by the shared Stopwatch. Typed return violations and collaborator failures propagate.
- Counters and timing are invocation-local, including reentrant executions. Injected strategies, closures and result objects are retained by reference; callers own their state. The executor keeps the last outcome until another attempt is admitted, then releases its own references to that outcome before invoking the next operation. It does not force garbage collection, close caller-owned resources or destroy objects retained elsewhere. The final budget check commits admission: cleanup triggered by releasing the previous outcome may consume time before the next operation, and that time belongs to the admitted attempt. Cleanup failures propagate without retry classification. Use `beforeWait` for explicit resource cleanup that must occur before the final budget check. Snapshot fields are readonly, not a deep copy of arbitrary payloads.

Retry is not a transaction manager or an idempotency guarantee. Do not retry a non-replayable side effect after an ambiguous failure without a stable idempotency key or reconciliation. Avoid nested independent retry loops; choose the layer responsible for retry. A durable queue should reschedule rather than block its worker during long waits.

## Development

```sh
composer test:standalone
composer test
composer analyse
composer coverage  # requires a coverage driver; target >= 95%
composer mutate    # requires a coverage driver; target >= 90%
```

With PHP 8.4+ and checkouts of Backoff and Clock, the same contracts can also be exercised without Composer or a vendor directory:

```sh
php tests/runner-regression.php
php tests/run.php --backoff-source=.ci/backoff/src --clock-source=.ci/clock/src
```

The explicit source mode is a test-only bootstrap for Retry and the supplied Backoff and Clock sources. It does not silently fall back from Composer, download dependencies, or verify package publication, Composer resolution, Pest, static analysis or coverage. CI runs the source-mode and Composer-based checks with stable Backoff and the exact unpublished Clock source fixture.

The standalone runner and Pest execute the same named contract cases. The standalone command also runs an isolated regression probe of its own exit status and diagnostic handling. The runner enables E_ALL independently of php.ini and fails on an unsuppressed diagnostic even if the operation catches the converted exception; bootstrap diagnostics also fail the suite. PHPUnit is configured to fail on warnings, notices, deprecations, risky tests and empty suites. Time and sleeps are controlled with test doubles; the suite also uses the actual FixedBackoff and composed ExponentialBackoff, JitteredBackoff and FullJitter strategies with deterministic random draws. Boundary cases exercise named functions, static and instance methods, invokable objects, by-reference method arguments, all exception allowlist entries, and extreme negative integers. The default executor has a real native smoke check; shared clock/sleeper composition verifies interrupted waits, platform-safe delay splitting, clock faults and representable time boundaries. A closed-form timing oracle independently checks 1,512 configurations. A deterministic absolute-timeline oracle checks another 2,500 variable-cost schedules, asserting complete callback and sleep traces, terminal reasons, original exception identity and elapsed times, including origins near the maximum representable integer nanosecond tick. The case registry rejects empty suites and duplicate names across case groups. Regression cases cover immediate and deferred reassignment of callback arguments passed by reference, preserving the original result, exception, delay and deadline. CI tests Linux on PHP 8.4/8.5 and Windows on PHP 8.4. Coverage runs on Linux PHP 8.4; mutation testing runs on manual workflow dispatch and on the clock-unification branch. Coverage and mutation thresholds are targets, not measured claims. See [design specification](docs/design.md) for precise sequencing and acceptance criteria.

## Unified time contracts (unreleased)

The executor uses Clock 2.1's `MonotonicClockInterface`, `SleeperInterface`, `MonotonicClock`, `NativeSleeper`, and `Stopwatch` directly. Retry-local interfaces and native adapters are removed. A supplied sleeper may return early; the executor requires the shared clock to eventually advance (or a collaborator to throw). It measures the entire delay from the latest admission sample, splits requests at 3,600,000 ms, rounds partial remaining waits upward to a microsecond, credits observed oversleep, and checks the admission budget after each wait. No absolute deadline addition or full-delay unit multiplication is required. Integer nanosecond clocks retain exact elapsed arithmetic within their representable range; floating clocks retain Clock's precision limits. Reports floor elapsed nanoseconds divided by one million, not differences of truncated absolute ticks. An elapsed value outside the integer-millisecond report range throws OverflowException. All configured integer millisecond limits remain accepted; time sources must represent the elapsed interval. Use a shared ManualMonotonicClock and ManualSleeper in deterministic tests.

Retry waits now measure from the last admission sample using `Stopwatch::markLastSample()` and `elapsedSinceMarkNanoseconds()`. Both reuse validated raw readings, so a change from integer to floating representation cannot shorten a representable wait through cancellation of rounded elapsed reports. No additional clock readings, native adapters, or time-source contracts are introduced. Floating readings retain their inherent precision limits. CI pins Clock commit `728700c39c9524abb3e13b954aab1b21bdd35151` and supplies local version metadata 2.1.0 only in the disposable test checkout; no release or production Composer repository override is committed.
