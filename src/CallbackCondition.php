<?php

declare(strict_types=1);

namespace Componenta\Retry;

use Closure;
use UnexpectedValueException;

final readonly class CallbackCondition implements RetryConditionInterface
{
    /** @var Closure(RetryAttempt<mixed>): bool */
    private Closure $predicate;

    /** @param callable(RetryAttempt<mixed>): bool $predicate */
    public function __construct(callable $predicate)
    {
        $this->predicate = Closure::fromCallable($predicate);
    }

    public function shouldRetry(RetryAttempt $attempt): bool
    {
        /** @var mixed $retry */
        $retry = ($this->predicate)($attempt);
        if (!is_bool($retry)) {
            throw new UnexpectedValueException('Retry predicate must return bool.');
        }
        return $retry;
    }
}
