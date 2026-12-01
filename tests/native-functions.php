<?php

declare(strict_types=1);

namespace Componenta\Retry\Tests {
    use Closure;

    /** Test-only seam for the native calls; always reset in finally. */
    final class NativeCalls
    {
        public static ?Closure $sleep = null;
        public static ?Closure $clock = null;
    }
}

namespace Componenta\Retry {
    use Componenta\Retry\Tests\NativeCalls;

    function time_nanosleep(int $seconds, int $nanoseconds): array|bool
    {
        return NativeCalls::$sleep === null
            ? \time_nanosleep($seconds, $nanoseconds)
            : (NativeCalls::$sleep)($seconds, $nanoseconds);
    }

    function hrtime(bool $as_number = false): array|int|float|false
    {
        return NativeCalls::$clock === null
            ? \hrtime($as_number)
            : (NativeCalls::$clock)($as_number);
    }
}
