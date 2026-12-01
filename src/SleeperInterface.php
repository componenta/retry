<?php

declare(strict_types=1);

namespace Componenta\Retry;

interface SleeperInterface
{
    /** Wait for at least the requested nonnegative delay, in milliseconds, or throw. */
    public function sleep(int $milliseconds): void;
}
