<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Internal;

use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;

/**
 * Core default: zero exporter, zero cardinality, zero I/O (D25).
 */
final class NullSignalRecorder implements SignalRecorder
{
    public function count(SignalName $signal, int $value, array $labels = []): void {}

    public function gauge(SignalName $signal, float $value, array $labels = []): void {}

    public function trace(string $name, array $fields = []): void {}
}
