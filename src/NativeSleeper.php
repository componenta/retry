<?php

declare(strict_types=1);

namespace Componenta\Retry;

use InvalidArgumentException;
use RuntimeException;

final readonly class NativeSleeper implements SleeperInterface
{
    public function sleep(int $milliseconds): void
    {
        if ($milliseconds < 0) {
            throw new InvalidArgumentException('Delay must be nonnegative.');
        }
        // PHP's Windows nanosleep converts to unsigned 32-bit microseconds.
        // Bound each native request below that limit on every platform.
        while ($milliseconds > 0) {
            $chunk = min($milliseconds, 3_600_000);
            $seconds = intdiv($chunk, 1000);
            $nanoseconds = ($chunk % 1000) * 1_000_000;

            do {
                $remaining = time_nanosleep($seconds, $nanoseconds);
                if ($remaining === true) {
                    break;
                }
                if ($remaining === false) {
                    throw new RuntimeException('Native sleep failed.');
                }

                $seconds = $remaining['seconds'];
                // Windows truncates sub-microsecond fractions. Round a signal's
                // remainder up instead so it cannot shorten the requested wait.
                $nanoseconds = intdiv($remaining['nanoseconds'] + 999, 1000) * 1000;
                if ($nanoseconds === 1_000_000_000) {
                    ++$seconds;
                    $nanoseconds = 0;
                }
            } while (true);

            $milliseconds -= $chunk;
        }
    }
}
