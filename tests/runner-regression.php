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
function executeRunner(string $root, string ...$arguments): array
{
    $process = proc_open([PHP_BINARY, '-d', 'error_reporting=0', '-d', 'display_errors=stderr', $root . '/tests/run.php', ...$arguments],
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
    // Explicit source mode must neither load Composer nor conceal an invalid path.
    check(mkdir($root . '/src') && mkdir($root . '/backoff source') && mkdir($root . '/clock source'), 'Cannot create source fixtures.');
    check(file_put_contents($root . '/vendor/autoload.php', '<?php throw new RuntimeException("unexpected Composer bootstrap");') !== false,
        'Cannot write Composer exclusion fixture.');
    check(file_put_contents($root . '/src/RunnerProbe.php', '<?php namespace Componenta\\Retry; final class RunnerProbe {}') !== false,
        'Cannot write Retry source fixture.');
    check(file_put_contents($root . '/backoff source/BackoffInterface.php', '<?php namespace Componenta\\Backoff; interface BackoffInterface {}') !== false,
        'Cannot write Backoff source fixture.');
    check(file_put_contents($root . '/clock source/MonotonicClockInterface.php', '<?php namespace Componenta\\Clock; interface MonotonicClockInterface {}') !== false,
        'Cannot write Clock source fixture.');
    $sourceCases = <<<'CASES'
<?php
namespace Componenta\Retry\Tests;
function cases(): array
{
    return ['explicit source bootstrap' => static function (): void {
        if (!class_exists(\Componenta\Retry\RunnerProbe::class) || !interface_exists(\Componenta\Backoff\BackoffInterface::class) || !interface_exists(\Componenta\Clock\MonotonicClockInterface::class)) {
            throw new \RuntimeException('Expected all three source namespaces.');
        }
    }];
}
CASES;
    check(file_put_contents($root . '/tests/cases.php', $sourceCases) !== false, 'Cannot write source test fixture.');
    [$code, $stdout, $stderr] = executeRunner($root, '--backoff-source=backoff source', '--clock-source=clock source');
    check($code === 0 && str_contains($stdout, 'PASS explicit source bootstrap') && $stderr === '',
        'Source bootstrap failed: ' . $stdout . $stderr);
    foreach ([
        ['--backoff-source=', '--clock-source=clock source'],
        ['--backoff-source=missing', '--clock-source=clock source'],
        ['--backoff-source=backoff source', '--clock-source='],
        ['--backoff-source=backoff source', '--clock-source=missing'],
        ['--backoff-source=backoff source'],
        ['--unknown'],
    ] as $arguments) {
        [$code, $stdout, $stderr] = executeRunner($root, ...$arguments);
        check($code !== 0 && !str_contains($stdout, 'PASS ') && !str_contains($stderr, 'unexpected Composer bootstrap'),
            'Invalid source argument did not fail before loading dependencies: ' . implode(' ', $arguments));
    }
    echo "Standalone runner regression checks passed.\n";
} finally {
    foreach (['/tests/run.php', '/tests/cases.php', '/vendor/autoload.php', '/src/RunnerProbe.php', '/backoff source/BackoffInterface.php', '/clock source/MonotonicClockInterface.php'] as $path) {
        if (is_file($root . $path)) { unlink($root . $path); }
    }
    foreach (['/src', '/backoff source', '/clock source'] as $directory) {
        if (is_dir($root . $directory)) { rmdir($root . $directory); }
    }
    rmdir($root . '/tests');
    rmdir($root . '/vendor');
    rmdir($root);
}
