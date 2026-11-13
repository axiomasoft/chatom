<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Plugin;

use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Signals;
use Chatom\Webhooks\Enums\Internal\WebhookDeliveryStatus;
use Illuminate\Console\Scheduling\Schedule;

/** Webhook delivery backlog: counts by status, outbox age, deliveries that gave up, and whether the relay is scheduled. */
final readonly class WebhookBacklogDoctorSlice implements HealthCheck
{
    public function __construct(private Signals $signals, private SpaceTransactions $transactions) {}

    public function code(): string
    {
        return 'DOC-BACKLOG';
    }

    public function slice(Space $space): array
    {
        $connection = $this->transactions->connection(SpaceId::from($space->getId()));
        $schema = $connection->getSchemaBuilder();
        $deliveries = $space->table('webhook_deliveries');
        $outbox = $space->table('outbox');

        if (! $schema->hasTable($deliveries)) {
            return [[new DoctorFinding(
                code: 'DOC-BACKLOG-010',
                severity: Severity::Info,
                slice: 'DOC-BACKLOG',
                message: 'The webhook delivery table does not exist, so the backlog was not counted.',
                remediation: 'Run chatom:schema:sync and migrate.',
            )], ['due' => 0, 'leased' => 0, 'dead' => 0, 'suppressed' => 0, 'outbox_age_seconds' => 0]];
        }

        $now = now();
        $due = $connection->table($deliveries)
            ->whereIn('status', WebhookDeliveryStatus::values(WebhookDeliveryStatus::Pending, WebhookDeliveryStatus::Retryable, WebhookDeliveryStatus::Failed))
            ->where('next_retry_at', '<=', $now)
            ->count();
        $leased = $connection->table($deliveries)
            ->where('status', WebhookDeliveryStatus::Leased->value)
            ->where('lease_expires_at', '>', $now)
            ->count();
        $dead = $connection->table($deliveries)->where('status', WebhookDeliveryStatus::Dead->value)->count();
        $suppressed = $connection->table($deliveries)->where('status', WebhookDeliveryStatus::Suppressed->value)->count();

        $age = 0.0;

        if ($schema->hasTable($outbox)) {
            $oldest = $connection->table($outbox)
                ->whereIn('status', ['open', 'pending'])
                ->where('available_at', '<=', $now)
                ->min('available_at');

            if (is_string($oldest) && $oldest !== '') {
                // Carbon 3 returns a signed difference (oldest - now). Age is how long the row has waited.
                $age = max(0, -$now->diffInSeconds($oldest));
            }
        }

        $this->signals->outboxAge(seconds: $age, due: $due);

        $findings = [];

        if ($dead > 0) {
            $findings[] = new DoctorFinding(
                code: 'DOC-BACKLOG-001',
                severity: Severity::Warning,
                slice: 'DOC-BACKLOG',
                message: "{$dead} webhook deliveries gave up after their last retry.",
                remediation: 'Fix the receiving endpoint, then resend them with chatom:webhooks:redrive --identity=<event_id>|<destination_revision> (a dry-run unless you pass --apply).',
            );
        }

        $relayScheduled = $this->relayScheduled();

        $endpoints = $space->table('webhook_endpoints');

        if (! $relayScheduled && $schema->hasTable($endpoints) && $connection->table($endpoints)->where('is_active', true)->exists()) {
            $findings[] = new DoctorFinding(
                code: 'DOC-BACKLOG-002',
                severity: Severity::Warning,
                slice: 'DOC-BACKLOG',
                message: 'Webhook endpoints are active but chatom:relay is not scheduled, so nothing is delivered.',
                remediation: "Schedule it: Schedule::command('chatom:relay')->everyMinute()->withoutOverlapping(), and Schedule::command('chatom:webhooks:retry')->everyMinute()->withoutOverlapping() for retries.",
            );
        }

        return [$findings, [
            'relay_scheduled' => $relayScheduled,
            'due' => $due,
            'leased' => $leased,
            'dead' => $dead,
            'suppressed' => $suppressed,
            'outbox_age_seconds' => $age,
        ]];
    }

    private function relayScheduled(): bool
    {
        // The schedule is only bound once the console kernel defines it; unbound means nothing is scheduled.
        if (! app()->bound(Schedule::class)) {
            return false;
        }

        foreach (resolve(Schedule::class)->events() as $event) {
            if (str_contains($event->command ?? $event->description ?? '', 'chatom:relay')) {
                return true;
            }
        }

        return false;
    }
}
