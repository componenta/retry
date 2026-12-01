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
        if ($milliseconds === 0) {
            return;
        }
        $seconds = intdiv($milliseconds, 1000);
        $nanoseconds = ($milliseconds % 1000) * 1_000_000;
        do {
            $remaining = time_nanosleep($seconds, $nanoseconds);
            if ($remaining === true) {
                return;
            }
            if ($remaining === false) {
                throw new RuntimeException('Native sleep failed.');
            }
            $seconds = $remaining['seconds'];
            $nanoseconds = $remaining['nanoseconds'];
        } while (true);
    }
}
