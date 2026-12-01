<?php

declare(strict_types=1);

namespace Componenta\Retry;

interface MonotonicClockInterface
{
    /** Return nonnegative nondecreasing integer millisecond ticks with arbitrary origin. */
    public function nowMilliseconds(): int;
}
