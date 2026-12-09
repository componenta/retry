<?php

declare(strict_types=1);

namespace Componenta\Retry;

use InvalidArgumentException;
use Throwable;

final readonly class RetryOnException implements RetryConditionInterface
{
    /** @var non-empty-list<class-string<Throwable>> */
    private array $types;

    /**
     * @param class-string<Throwable> $type
     * @param class-string<Throwable> ...$otherTypes
     */
    public function __construct(string $type, string ...$otherTypes)
    {
        $types = [$type, ...array_values($otherTypes)];
        foreach ($types as $candidate) {
            /** @var string $candidate */
            if (!is_a($candidate, Throwable::class, true)) {
                throw new InvalidArgumentException('Expected a Throwable type: ' . $candidate);
            }
        }
        $this->types = $types;
    }

    public function shouldRetry(RetryAttempt $attempt): bool
    {
        $exception = $attempt->exception;
        if ($exception === null) {
            return false;
        }
        foreach ($this->types as $type) {
            if ($exception instanceof $type) {
                return true;
            }
        }
        return false;
    }
}
