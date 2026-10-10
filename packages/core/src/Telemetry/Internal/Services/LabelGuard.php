<?php

declare(strict_types=1);

namespace Chatom\Telemetry\Internal\Services;

use BackedEnum;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Internal\Services\ProjectionRepairRegistry;
use Chatom\Telemetry\Enums\MetricOperation;
use Chatom\Telemetry\Enums\MetricOutcome;
use Chatom\Telemetry\Enums\SignalName;

/**
 * Drops deny labels and coerces remaining values onto closed enums.
 */
final class LabelGuard
{
    /**
     * @param  array<string, mixed>  $labels
     * @return array<string, string>
     */
    public static function metric(SignalName $signal, array $labels): array
    {
        if (! $signal->isMetric()) {
            return [];
        }

        $allowed = $signal->allowedLabels();
        $clean = [];

        foreach ($labels as $key => $value) {
            if (! in_array($key, $allowed, true)) {
                continue;
            }

            $normalized = self::normalize(signal: $signal, key: $key, value: $value);

            if ($normalized !== null) {
                $clean[$key] = $normalized;
            }
        }

        return $clean;
    }

    private static function normalize(SignalName $signal, string $key, mixed $value): ?string
    {
        if (! is_string($value) && ! $value instanceof BackedEnum) {
            return null;
        }

        $raw = $value instanceof BackedEnum ? (string) $value->value : $value;

        return match ($key) {
            'operation' => MetricOperation::fromOperation($raw)->value,
            'outcome' => self::outcome(signal: $signal, raw: $raw),
            'failure_class' => in_array($raw, resolve(PluginContributions::class)->telemetryLabels('failure_class'), true) ? $raw : null,
            // Only projections with a registered rebuilder: core's and those of the enabled plugins.
            'projection' => resolve(ProjectionRepairRegistry::class)->find($raw) instanceof ProjectionRebuilder ? $raw : null,
            default => null,
        };
    }

    private static function outcome(SignalName $signal, string $raw): ?string
    {
        $direct = MetricOutcome::tryFrom($raw);

        if ($direct instanceof MetricOutcome) {
            return $direct->value;
        }

        return match ($signal) {
            SignalName::SendOutcome, SignalName::RecoveryFail => MetricOutcome::fromReceipt($raw)->value,
            SignalName::DeliveryOutcome, SignalName::Dlq => MetricOutcome::fromDeliveryStatus($raw)->value,
            default => null,
        };
    }
}
