<?php

declare(strict_types=1);

namespace Componenta\Retry;

use InvalidArgumentException;
use Throwable;

/** @template-covariant T */
final readonly class RetryAttempt
{
    /** @param T|null $result */
    private function __construct(
        public int $attemptNumber,
        public int $elapsedMilliseconds,
        public mixed $result,
        public ?Throwable $exception,
    ) {
        if ($attemptNumber < 1 || $elapsedMilliseconds < 0) {
            throw new InvalidArgumentException('Invalid attempt number or elapsed time.');
        }
    }

    /**
     * @template V
     * @param V $result
     * @return self<V>
     */
    public static function returned(int $attemptNumber, int $elapsedMilliseconds, mixed $result): self
    {
        return new self($attemptNumber, $elapsedMilliseconds, $result, null);
    }

    /** @return self<never> */
    public static function thrown(int $attemptNumber, int $elapsedMilliseconds, Throwable $exception): self
    {
        return new self($attemptNumber, $elapsedMilliseconds, null, $exception);
    }

    /** @return T */
    public function unwrap(): mixed
    {
        if ($this->exception !== null) {
            throw $this->exception;
        }
        /** @var T $result */
        $result = $this->result;
        return $result;
    }
}
