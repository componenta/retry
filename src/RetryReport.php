<?php

declare(strict_types=1);

namespace Componenta\Retry;

use InvalidArgumentException;

/** @template-covariant T */
final readonly class RetryReport
{
    /** @param RetryAttempt<T> $lastAttempt */
    public function __construct(
        public RetryAttempt $lastAttempt,
        public StopReason $reason,
        public int $elapsedMilliseconds,
    ) {
        if ($elapsedMilliseconds < $lastAttempt->elapsedMilliseconds) {
            throw new InvalidArgumentException('Report elapsed time cannot precede the last attempt.');
        }
    }

    /** @return T */
    public function unwrap(): mixed
    {
        return $this->lastAttempt->unwrap();
    }
}
