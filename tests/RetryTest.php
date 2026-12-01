<?php

declare(strict_types=1);

use function Componenta\Retry\Tests\cases;

require_once __DIR__ . '/cases.php';

foreach (cases() as $name => $case) {
    test($name, function () use ($case): void {
        $case();
    });
}
