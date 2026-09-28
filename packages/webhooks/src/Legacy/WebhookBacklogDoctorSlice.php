<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Legacy;

use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Plugins\Legacy\DoctorSliceContributor;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelTransaction;
use Chatom\Telemetry\Signals;

/** @internal Temporary seam; replaced by the plugin registrar. */
final readonly class WebhookBacklogDoctorSlice implements DoctorSliceContributor
{
    public function __construct(private Signals $signals) {}

    public function sliceCode(): string
    {
        return 'DOC-BACKLOG';
    }

    public function slice(Panel $panel): array
    {
        $connection = PanelTransaction::connection($panel);
        $schema = $connection->getSchemaBuilder();
        $deliveries = $panel->table('webhook_deliveries');
        $outbox = $panel->table('outbox');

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
                remediation: 'Inspect SIG-DLQ and use P10.4 redrive; do not auto-replay.',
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
