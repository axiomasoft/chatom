<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Audits;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Telemetry\Signals;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Support\Str;

/**
 * REC-DLQ-REDRIVE: replay named dead attempts. Same identity. No leased/suppressed bypass.
 */
final class DlqRedrive
{
    public function __construct(
        private readonly DeliveryGate $gate,
        private readonly Audits $audits,
        private readonly Signals $signals,
    ) {}

    /**
     * @param  list<string>  $identities  event_id|destination_revision
     * @return array{schema: string, count: int, rows: list<array{identity: string, status: string|null, eligible: bool}>, outcome: string}
     */
    public function dryRun(array $identities, ActorRef $actor): array
    {
        $rows = [];

        foreach ($this->normalize($identities) as $identity) {
            $delivery = $this->find($identity);
            $rows[] = [
                'identity' => $identity,
                'status' => $delivery?->status,
                'eligible' => $delivery instanceof WebhookDelivery && $delivery->status === 'dead',
            ];
        }

        $manifest = [
            'schema' => 'chatom-redrive-manifest/v1',
            'count' => count($rows),
            'rows' => $rows,
            'outcome' => RepairOutcome::DryRun->value,
        ];
        $this->audit($actor, $identities, RepairOutcome::DryRun);

        return $manifest;
    }

    /**
     * @param  list<string>  $identities
     * @return array{schema: string, count: int, rows: list<array{identity: string, outcome: string, reason?: string}>}
     */
    public function apply(array $identities, ActorRef $actor): array
    {
        $results = [];

        foreach ($this->normalize($identities) as $identity) {
            $results[] = $this->applyOne($identity, $actor);
        }

        return [
            'schema' => 'chatom-redrive-manifest/v1',
            'count' => count($results),
            'rows' => $results,
        ];
    }

    /**
     * @return array{identity: string, outcome: string, reason?: string}
     */
    private function applyOne(string $identity, ActorRef $actor): array
    {
        $delivery = $this->find($identity);

        if (! $delivery instanceof WebhookDelivery) {
            $this->audit($actor, [$identity], RepairOutcome::Refused, 'not_found');

            return ['identity' => $identity, 'outcome' => RepairOutcome::Refused->value, 'reason' => 'not_found'];
        }

        if ($delivery->status === 'leased') {
            $this->audit($actor, [$identity], RepairOutcome::Refused, 'leased');

            return ['identity' => $identity, 'outcome' => RepairOutcome::Refused->value, 'reason' => 'leased'];
        }

        if ($delivery->status === 'suppressed') {
            $this->audit($actor, [$identity], RepairOutcome::Refused, 'suppressed');

            return ['identity' => $identity, 'outcome' => RepairOutcome::Refused->value, 'reason' => 'suppressed'];
        }

        if ($delivery->status !== 'dead') {
            $this->audit($actor, [$identity], RepairOutcome::Refused, 'not_dead');

            return ['identity' => $identity, 'outcome' => RepairOutcome::Refused->value, 'reason' => 'not_dead'];
        }

        $endpoint = WebhookEndpoint::query()->find($delivery->endpoint_id);

        if (! $endpoint instanceof WebhookEndpoint) {
            $this->audit($actor, [$identity], RepairOutcome::Refused, 'endpoint_missing');

            return ['identity' => $identity, 'outcome' => RepairOutcome::Refused->value, 'reason' => 'endpoint_missing'];
        }

        $denial = $this->gate->denial(delivery: $delivery, endpoint: $endpoint);

        if (is_string($denial)) {
            $updated = $this->casDead($delivery, [
                'status' => 'suppressed',
                'failure_class' => $denial,
                'next_retry_at' => null,
                'lease_token' => null,
                'lease_expires_at' => null,
            ]);
            $outcome = $updated ? RepairOutcome::Suppressed : RepairOutcome::Refused;
            $this->audit($actor, [$identity], $outcome, $denial);

            return ['identity' => $identity, 'outcome' => $outcome->value, 'reason' => $denial];
        }

        $updated = $this->casDead($delivery, [
            'status' => 'pending',
            'attempts' => 0,
            'next_retry_at' => now(),
            'last_error' => null,
            'failure_class' => null,
            'lease_token' => null,
            'lease_expires_at' => null,
        ]);

        if (! $updated) {
            $this->audit($actor, [$identity], RepairOutcome::Refused, 'cas_lost');

            return ['identity' => $identity, 'outcome' => RepairOutcome::Refused->value, 'reason' => 'cas_lost'];
        }

        $this->audit($actor, [$identity], RepairOutcome::Applied);

        return ['identity' => $identity, 'outcome' => RepairOutcome::Applied->value];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function casDead(WebhookDelivery $delivery, array $values): bool
    {
        $values['updated_at'] = now();

        return $delivery->getConnection()->table($delivery->getTable())
            ->where($delivery->getKeyName(), $delivery->getKey())
            ->where('status', 'dead')
            ->update($values) === 1;
    }

    private function find(string $identity): ?WebhookDelivery
    {
        [$eventId, $revision] = array_pad(explode('|', $identity, 2), 2, '');

        if ($eventId === '' || $revision === '') {
            return null;
        }

        return WebhookDelivery::query()
            ->where('event_id', $eventId)
            ->where('destination_revision', $revision)
            ->first();
    }

    /**
     * @param  list<string>  $identities
     * @return list<string>
     */
    private function normalize(array $identities): array
    {
        return array_values(array_unique(array_filter(
            $identities,
            static fn (string $id): bool => $id !== '',
        )));
    }

    /**
     * @param  list<string>  $identities
     */
    private function audit(
        ActorRef $actor,
        array $identities,
        RepairOutcome $outcome,
        ?string $reason = null,
    ): void {
        $identity = $identities[0] ?? '';
        [$eventId, $revision] = array_pad(explode('|', $identity, 2), 2, '');
        $correlation = (string) Str::uuid();
        $this->audits->record(
            action: AuditAction::Redrive,
            actor: $actor,
            target: [
                'event_id' => $eventId,
                'destination_revision' => $revision,
                'reason_code' => $reason ?? $outcome->value,
                'count' => (string) count($identities),
            ],
            outcome: $outcome->value,
            correlationId: $correlation,
        );
        $this->signals->corr($correlation, 'redrive.'.$outcome->value);
    }
}
