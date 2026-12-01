# Retry core: design and acceptance specification

## Scope and evidence

New standalone synchronous library for PHP 8.4+ (64-bit), MIT, namespace Componenta\\Retry. No consumer migrations, framework, queue, HTTP, DI, persistence, async runtime or release in this slice. Backoff main currently exposes Componenta\\Backoff\\BackoffInterface::delayFor(int $retryOrdinal): int, milliseconds, 1-based retry ordinals. Reuse it rather than duplicate delay algorithms. Clock's PSR-20 calendar time is unsuitable for elapsed budgets. No stable Backoff 1.0 tag was found; development can use a root-only VCS/path override and explicit dev-main constraint; do not claim registry installability before publication. Require ^1.0 in the eventual library manifest (development installation needs an explicit root override or compatible published release).

Reviewed: Laravel retry helper (simple call, exception-centric), Symfony RetryableHttpClient (HTTP-specific strategies), Resilience4j (result/exception predicates), Failsafe (attempt/duration limits, failure handling and final outcome), AWS Builders Library (bounded retries, jitter, idempotency, one retry owner). References:
- https://laravel.com/php/docs/master/helpers
- https://symfony.com/doc/current/http_client.html#retry-failed-requests
- https://resilience4j.readme.io/docs/retry
- https://failsafe.dev/retry/
- https://aws.amazon.com/builders-library/timeouts-retries-and-backoff-with-jitter/
- https://github.com/componenta/backoff/blob/main/src/BackoffInterface.php
- https://github.com/componenta/clock
- https://github.com/componenta/cqrs-retry

## Normative API

- RetryExecutor (final readonly orchestrator): constructor optional SleeperInterface and MonotonicClockInterface with native implementations. execute(callable $operation, RetryPolicy $policy, ?callable $beforeWait = null): mixed; run(same arguments): RetryReport. Operation is invoked with zero arguments. execute unwraps run's last outcome, preserving returned value or identical Throwable. run returns a report even on operation exceptions, but does not suppress collaborator failures. No independent executor interface until substitution is actually needed.
- RetryPolicy (final readonly): maxAttempts >= 1, BackoffInterface, RetryConditionInterface, nullable positive maxElapsedMilliseconds, optional callable minimumDelay(RetryAttempt): int. Required classifier and count; no implicit universal retries. The optional delay floor serves contextual Retry-After adapters, combines by max, never shortens a requested delay. Clock, sleeper and policy strategies are retained by reference; callers own their state and concurrency safety.
- RetryConditionInterface::shouldRetry(RetryAttempt $attempt): bool. RetryOnException accepts one or more explicit Throwable class names/interfaces extending Throwable (subtypes match); CallbackCondition supports result, exception, mixed and business-specific predicates. No arbitrary default retry of programming errors.
- RetryAttempt: immutable snapshot of attemptNumber (1-based), elapsedMilliseconds (after invocation), result and nullable exception. Private construction + returned/thrown factories; a returned Throwable is a value, not a thrown exception. Null, false, zero, objects, arrays remain ordinary values. unwrap() returns result or throws original object. Object payloads intentionally retain identity, not deep copies.
- RetryReport: immutable lastAttempt, StopReason enum (ConditionDeclined, AttemptsExhausted, TimeBudgetExhausted), elapsedMilliseconds at termination. Final result can still be retry-worthy after exhaustion; execute returns it (as HTTP adapters need the final response), run distinguishes why execution stopped. No array of all attempts or unbounded retention.
- SleeperInterface::sleep(int $milliseconds): void. Nonnegative integer milliseconds; NativeSleeper uses time_nanosleep(seconds, nanoseconds) with remainder loop for interrupted sleeps, checks false; no overflowing milliseconds-to-microseconds conversion.
- MonotonicClockInterface::nowMilliseconds(): int. Nonnegative nondecreasing integer ticks, same source within invocation. NativeMonotonicClock uses intdiv(hrtime(true), 1_000_000) with explicit failure if unavailable. Time is measured at millisecond tick precision. Backward ticks or negative ticks are invalid collaborator outputs.
- beforeWait(RetryAttempt $attempt, int $delayMilliseconds): void optional observer/cleanup hook, after candidate fits limits, before wait (also for zero delay). A subsequent time check may still deny retry. Hook failure propagates, not retried. No implicit logger or event bus.

## Sequencing and invariants

1. Read start tick; first invocation always allowed. Each operation executes at most maxAttempts times, including initial invocation. Only operation call is caught (Throwable). Never catch failures from clock, classifier, delay, hook or sleeper as operation failures.
2. Read tick after operation, form snapshot, evaluate classifier exactly once per operation, including last attempt. If declined, stop with ConditionDeclined. If approved but maxAttempts reached, stop with AttemptsExhausted (priority over budget). Otherwise read current tick; if elapsed >= budget, stop with TimeBudgetExhausted.
3. Compute backoff delay for upcoming retry ordinal equal to completed attempt number. Reject negative delay. If configured, compute contextual minimum and reject negative/non-integer outputs. Final delay is max of the two, never added or converted through float. Recheck elapsed after these collaborators. If delay >= remaining budget, stop without sleep; equality is rejected because the deadline is exclusive. No shortening.
4. Call beforeWait if present; recheck elapsed and fit after it; skip sleeper on zero delay. Recheck budget after sleeping (oversleep may forbid next attempt). Increment only if starting the next attempt; no overflow even at PHP_INT_MAX because exhaustion is checked before increment.
5. Budget is retry admission, not a hard timeout and cannot interrupt user code, native sleep or collaborators; initial or already-running call can complete late. The accepted result is still returned. Reentrant runs have local counters and independent budgets; custom mutable strategies may share their own state. PHP 64-bit only; all arithmetic on nonnegative int ticks, subtract only after checking monotonicity. No global mutable state.

If callbacks return wrong types, throw UnexpectedValueException where runtime validation is possible; declared PHP return type failures and thrown collaborator errors propagate unchanged. Invalid scalar configuration raises InvalidArgumentException. Stop reasons are not translated into new exceptions. No safety guarantee for arbitrary repeated side effects. Operations must be replay-safe/idempotent; use the same idempotency key and fresh per-attempt transaction as appropriate. Do not retry at every layer; queue rescheduling is not blocking sleep. HTTP header parsing and replayability checks belong in the adapter.

## Proof and plan

1. Test first: exact attempt counts and delay ordinals; first success, transient recovery, exhaustion, predicate rejection, returned Throwable and null/false/zero; identity of terminal exception and value; no work beyond limit. Verify failing tests before implementing.
2. Deterministic fake monotonic clock and recording sleeper: exact deadline, work time, delay computation, hook time, oversleep, zero delay, backwards time, extreme integer values, reentrancy. No real-time assertions. Test collaborator exceptions and invalid outputs without retrying.
3. Test native sleeper zero/negative and clock contract, exception matching including subtype, configuration validation. Add Pest and a standalone runner sharing named cases, PHPStan maximum level, coverage and mutation commands; target >=95% line coverage and >=90% mutation score without weakening assertions. CI PHP 8.4/8.5; dependency publication must be checked separately. Do not claim a metric unless executed. Review code against this spec and document constraints in README.
