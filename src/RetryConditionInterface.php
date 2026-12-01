<?php

declare(strict_types=1);

namespace Componenta\Retry;

interface RetryConditionInterface
{
    /** @param RetryAttempt<mixed> $attempt */
    public function shouldRetry(RetryAttempt $attempt): bool;
}
