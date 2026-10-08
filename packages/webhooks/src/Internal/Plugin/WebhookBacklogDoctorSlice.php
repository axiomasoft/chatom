<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Plugin;

use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Signals;

/** Contribution registered through the plugin registrar. */
final readonly class WebhookBacklogDoctorSlice implements HealthCheck
{
    public function __construct(private Signals $signals) {}

    public function code(): string
    {
        return 'DOC-BACKLOG';
    }

    public function slice(Space $space): array
    {
        $connection = resolve(SpaceTransactions::class)->connection(SpaceId::from(($space)->getId()));
        $schema = $connection->getSchemaBuilder();
        $deliveries = $space->table('webhook_deliveries');
        $outbox = $space->table('outbox');

        if (! $schema->hasTable($deliveries)) {
            return [[new DoctorFinding(
                code: 'DOC-BACKLOG-010',
                severity: 'info',
                slice: 'DOC-BACKLOG',
                message: 'Delivery tables are absent; backlog counts are skipped.',
                remediation: 'Install the webhooks companion when webhook fan-out is required.',
            )], ['due' => 0, 'leased' => 0, 'dead' => 0, 'suppressed' => 0, 'outbox_age_seconds' => 0]];
        }

        $now = now();
        $due = $connection->table($deliveries)
            ->whereIn('status', ['pending', 'retryable', 'failed'])
            ->where('next_retry_at', '<=', $now)
            ->count();
        $leased = $connection->table($deliveries)
            ->where('status', 'leased')
            ->where('lease_expires_at', '>', $now)
            ->count();
        $dead = $connection->table($deliveries)->where('status', 'dead')->count();
        $suppressed = $connection->table($deliveries)->where('status', 'suppressed')->count();

        $age = 0.0;

        if ($schema->hasTable($outbox)) {
            $oldest = $connection->table($outbox)
                ->whereIn('status', ['open', 'pending'])
                ->where('available_at', '<=', $now)
                ->min('available_at');

            if (is_string($oldest) && $oldest !== '') {
                $age = $now->diffInSeconds($oldest);
            }
        }

        $this->signals->outboxAge(seconds: $age, due: $due);

        $findings = [];

        if ($dead > 0) {
            $findings[] = new DoctorFinding(
                code: 'DOC-BACKLOG-001',
                severity: 'warning',
                slice: 'DOC-BACKLOG',
                message: 'Dead-letter deliveries are present.',
                remediation: 'Inspect SIG-DLQ and run chatom:redrive with explicit identities in dry-run mode before applying.',
            );
        }

        return [$findings, [
            'due' => $due,
            'leased' => $leased,
            'dead' => $dead,
            'suppressed' => $suppressed,
            'outbox_age_seconds' => $age,
        ]];
    }
}
