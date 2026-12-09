<?php

declare(strict_types=1);

namespace Componenta\Retry;

use RuntimeException;

final readonly class NativeMonotonicClock implements MonotonicClockInterface
{
    public function nowMilliseconds(): int
    {
        /** @var int|float|false $nanoseconds */
        $nanoseconds = hrtime(true);
        if (!is_int($nanoseconds) || $nanoseconds < 0) {
            throw new RuntimeException('Nonnegative integer monotonic time is unavailable.');
        }
        return intdiv($nanoseconds, 1_000_000);
    }
}
