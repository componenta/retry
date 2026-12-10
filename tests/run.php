<?php

declare(strict_types=1);

// A developer's php.ini must not silently weaken the contract suite.
error_reporting(E_ALL);
$diagnostic = null;
set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$diagnostic): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    $error = new ErrorException($message, 0, $severity, $file, $line);
    // The operation under test can catch Throwable (including our error).
    // Keep the first diagnostic so even a caught error fails the case.
    $diagnostic ??= $error;
    throw $error;
}, E_ALL);

$root = dirname(__DIR__);
if ($argc === 1) {
    require $root . '/vendor/autoload.php';
} elseif ($argc === 3 && str_starts_with($argv[1], '--backoff-source=') && str_starts_with($argv[2], '--clock-source=')) {
    // Explicit, test-only source mode. Do not silently fall back from Composer.
    $backoffSource = substr($argv[1], strlen('--backoff-source='));
    $clockSource = substr($argv[2], strlen('--clock-source='));
    $backoff = $backoffSource === '' ? false : realpath($backoffSource);
    $clock = $clockSource === '' ? false : realpath($clockSource);
    if ($backoff === false || !is_file($backoff . '/BackoffInterface.php')) {
        throw new InvalidArgumentException('Expected an existing Backoff src directory.');
    }
    if ($clock === false || !is_file($clock . '/MonotonicClockInterface.php')) {
        throw new InvalidArgumentException('Expected an existing Clock src directory.');
    }
    $prefixes = [
        'Componenta\\Retry\\' => $root . '/src',
        'Componenta\\Backoff\\' => $backoff,
        'Componenta\\Clock\\' => $clock,
    ];
    spl_autoload_register(static function (string $class) use ($prefixes): void {
        foreach ($prefixes as $prefix => $directory) {
            if (str_starts_with($class, $prefix)) {
                $path = $directory . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($path)) { require $path; }
                return;
            }
        }
    });
} else {
    throw new InvalidArgumentException('Usage: php tests/run.php [--backoff-source=/path/to/backoff/src --clock-source=/path/to/clock/src]');
}
require __DIR__ . '/cases.php';
$cases = Componenta\Retry\Tests\cases();
if ($diagnostic !== null) {
    throw $diagnostic;
}

$failed = 0;
foreach ($cases as $name => $case) {
    error_reporting(E_ALL);
    $diagnostic = null;
    try {
        $case();
        if ($diagnostic !== null) {
            throw $diagnostic;
        }
        echo "PASS $name\n";
    } catch (Throwable $error) {
        ++$failed;
        $error = $diagnostic ?? $error;
        fwrite(STDERR, "FAIL $name: {$error->getMessage()}\n");
    }
}
echo $failed === 0 ? "All contract cases passed.\n" : "$failed cases failed.\n";
exit($failed === 0 ? 0 : 1);
