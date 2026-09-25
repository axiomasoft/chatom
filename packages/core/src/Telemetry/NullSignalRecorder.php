<?php

declare(strict_types=1);

namespace Chatom\Telemetry;

use Chatom\Contracts\Telemetry\SignalRecorder;
use Chatom\Enums\Telemetry\SignalName;

/**
 * Core default: zero exporter, zero cardinality, zero I/O (D25).
 */
final class NullSignalRecorder implements SignalRecorder
{
    public function count(SignalName $signal, int $value, array $labels = []): void {}

    public function gauge(SignalName $signal, float $value, array $labels = []): void {}

    public function trace(string $name, array $fields = []): void {}
}
