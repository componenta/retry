<?php

declare(strict_types=1);

namespace Componenta\Retry;

use Closure;
use Componenta\Backoff\BackoffInterface;
use InvalidArgumentException;

final readonly class RetryPolicy
{
    /** @var (Closure(RetryAttempt<mixed>): int)|null */
    public ?Closure $minimumDelay;

    /** @param (callable(RetryAttempt<mixed>): int)|null $minimumDelay */
    public function __construct(
        public int $maxAttempts,
        public BackoffInterface $backoff,
        public RetryConditionInterface $condition,
        public ?int $maxElapsedMilliseconds = null,
        ?callable $minimumDelay = null,
    ) {
        if ($maxAttempts < 1 || ($maxElapsedMilliseconds !== null && $maxElapsedMilliseconds < 1)) {
            throw new InvalidArgumentException('Attempt limit and configured time budget must be positive.');
        }
        $this->minimumDelay = $minimumDelay === null ? null : Closure::fromCallable($minimumDelay);
    }
}
