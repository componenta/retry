<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/cases.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) { return false; }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
$failed = 0;
foreach (Componenta\Retry\Tests\cases() as $name => $case) {
    try { $case(); echo "PASS $name\n"; }
    catch (Throwable $error) { ++$failed; fwrite(STDERR, "FAIL $name: {$error->getMessage()}\n"); }
}
echo $failed === 0 ? "All contract cases passed.\n" : "$failed cases failed.\n";
exit($failed === 0 ? 0 : 1);
