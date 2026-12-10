<?php

declare(strict_types=1);

use Componenta\Backoff\FixedBackoff;
use Componenta\Clock\MonotonicClockInterface;
use Componenta\Retry\CallbackCondition;
use Componenta\Retry\RetryExecutor;
use Componenta\Retry\RetryPolicy;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$vectors = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$clock = new class implements MonotonicClockInterface {
    public int|float $now = 0;
    public function nowNanoseconds(): int|float { return $this->now; }
};
$executor = new RetryExecutor(clock: $clock);
$policy = new RetryPolicy(1, new FixedBackoff(0), new CallbackCondition(static fn (): bool => false));
$results = [];
foreach ($vectors as [$kind, $encoded]) {
    $clock->now = 0;
    $reading = match ($kind) {
        'int' => (int) $encoded,
        'float' => unpack('E', hex2bin($encoded))[1],
        default => throw new InvalidArgumentException('Unknown vector representation.'),
    };
    try {
        $report = $executor->run(static function () use ($clock, $reading): string {
            $clock->now = $reading;
            return 'ok';
        }, $policy);
        if ($report->unwrap() !== 'ok' || $report->lastAttempt->elapsedMilliseconds !== $report->elapsedMilliseconds) {
            throw new RuntimeException('Unexpected executor outcome.');
        }
        $results[] = (string) $report->elapsedMilliseconds;
    } catch (OverflowException) {
        $results[] = 'overflow';
    }
}
echo json_encode($results, JSON_THROW_ON_ERROR), PHP_EOL;
