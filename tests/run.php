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
require $root . '/vendor/autoload.php';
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
