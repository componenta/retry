<?php

declare(strict_types=1);

// Exercise the real standalone runner in isolated processes, without relying
// on PHPUnit, the library under test or the invoking machine's php.ini.
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'retry-runner-' . bin2hex(random_bytes(12));
if (!mkdir($root) || !mkdir($root . '/tests') || !mkdir($root . '/vendor')) {
    throw new RuntimeException('Cannot create runner fixture.');
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array{int, string, string} */
function executeRunner(string $root): array
{
    $process = proc_open([PHP_BINARY, '-d', 'error_reporting=0', '-d', 'display_errors=stderr', $root . '/tests/run.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot launch runner fixture.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
}

try {
    check(copy(__DIR__ . '/run.php', $root . '/tests/run.php'), 'Cannot copy standalone runner.');
    check(file_put_contents($root . '/vendor/autoload.php', '<?php') !== false, 'Cannot write bootstrap fixture.');
    $cases = <<<'CASES'
<?php
namespace Componenta\Retry\Tests;
function cases(): array
{
    return [
        'intentional suppression' => static function (): void { @trigger_error('suppressed probe', E_USER_NOTICE); },
        'deprecation' => static function (): void { trigger_error('deprecation probe', E_USER_DEPRECATED); },
        'caught diagnostic' => static function (): void {
            try { trigger_error('caught probe', E_USER_WARNING); } catch (\ErrorException) {}
        },
        'clean subsequent case' => static function (): void {},
    ];
}
CASES;
    check(file_put_contents($root . '/tests/cases.php', $cases) !== false, 'Cannot write test fixture.');
    [$code, $stdout, $stderr] = executeRunner($root);
    check($code === 1, 'Expected diagnostic failures, got exit ' . $code . ': ' . $stdout . $stderr);
    check(str_contains($stdout, 'PASS intentional suppression'), 'Intentional suppression was not respected.');
    check(str_contains($stderr, 'FAIL deprecation: deprecation probe'), 'Deprecation was not reported.');
    check(str_contains($stderr, 'FAIL caught diagnostic: caught probe'), 'Caught diagnostic was not reported.');
    check(str_contains($stdout, 'PASS clean subsequent case'), 'Diagnostic leaked into a later case.');
    check(str_contains($stdout, '2 cases failed.'), 'Unexpected failure count.');

    $bootstrap = '<?php try { trigger_error("bootstrap probe", E_USER_NOTICE); } catch (\ErrorException) {}';
    check(file_put_contents($root . '/vendor/autoload.php', $bootstrap) !== false, 'Cannot write failing bootstrap.');
    [$code, $stdout, $stderr] = executeRunner($root);
    check($code !== 0 && str_contains($stderr, 'bootstrap probe') && !str_contains($stdout, 'PASS '),
        'Caught bootstrap diagnostic did not abort the suite.');
    echo "Standalone runner regression checks passed.\n";
} finally {
    foreach (['/tests/run.php', '/tests/cases.php', '/vendor/autoload.php'] as $path) {
        if (is_file($root . $path)) { unlink($root . $path); }
    }
    rmdir($root . '/tests');
    rmdir($root . '/vendor');
    rmdir($root);
}
