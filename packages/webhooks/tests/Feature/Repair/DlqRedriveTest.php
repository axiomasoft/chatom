<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Contracts\AuditIds;
use Chatom\Audit\Data\AuditId;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Webhooks\Enums\Internal\SuppressionReason;
use Chatom\Webhooks\Internal\Services\DlqRedrive;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function redriveEndpoint(array $attributes = []): WebhookEndpoint
{
    return WebhookEndpoint::query()->create(array_merge([
        'space' => 'default',
        'url' => 'https://hooks.test/redrive',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
        'revision' => 1,
    ], $attributes));
}

function redriveDelivery(WebhookEndpoint $endpoint, array $attributes = []): WebhookDelivery
{
    return WebhookDelivery::query()->create(array_merge([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'event_id' => 'message.created:redrive-1',
        'destination_revision' => $endpoint->getKey().':1',
        'payload' => ['body' => 'secret-body'],
        'status' => 'dead',
        'attempts' => 5,
        'next_retry_at' => now()->subMinute(),
    ], $attributes));
}

function redriveIdentity(WebhookDelivery $delivery): string
{
    return $delivery->event_id.'|'.$delivery->destination_revision;
}

it('uses the public audit identity port for redrive intents', function (): void {
    $ids = new class implements AuditIds
    {
        public int $calls = 0;

        public function generate(): AuditId
        {
            $this->calls++;

            return new AuditId('019a0000-0000-7000-8000-000000000045');
        }
    };
    app()->instance(AuditIds::class, $ids);
    $delivery = redriveDelivery(redriveEndpoint());

    app(DlqRedrive::class)->apply([redriveIdentity($delivery)], ActorRef::of('operator', 'ops-redrive'));

    expect($ids->calls)->toBe(1)
        ->and(DB::table('chatom_audit_records')->sole()->id)->toBe('019a0000-0000-7000-8000-000000000045');
});

it('dry-runs dead identities without mutating attempts and audits A24', function (): void {
    $delivery = redriveDelivery(redriveEndpoint());
    $identity = redriveIdentity($delivery);

    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) !== 1) {
            return;
        }

        if (str_contains(strtolower($query->sql), 'chatom_audit_records')) {
            return;
        }

        if (str_contains(strtolower($query->sql), 'chatom_outbox_deliveries') && in_array('core.audit', $query->bindings, true)) {
            return;
        }

        $writes[] = $query->sql;
    });

    $manifest = app(DlqRedrive::class)->dryRun([$identity], ActorRef::of(type: 'operator', id: 'ops-redrive'));

    expect($manifest['outcome'])->toBe(RepairOutcome::DryRun->value)
        ->and($manifest['rows'][0]['eligible'])->toBeTrue()
        ->and($writes)->toBeEmpty()
        ->and($delivery->fresh()->status)->toBe('dead');

    $audit = DB::table('chatom_audit_records')->sole();
    expect($audit->action)->toBe(AuditAction::Redrive->value)
        ->and((string) $audit->target)->not->toContain('secret-body')
        ->and((string) $audit->target)->toContain($delivery->event_id);
});

it('redrives a dead attempt to pending with the same identity', function (): void {
    $delivery = redriveDelivery(redriveEndpoint());
    $identity = redriveIdentity($delivery);

    expect(Artisan::call('chatom:webhooks:redrive', [
        '--identity' => [$identity],
        '--apply' => true,
    ]))->toBe(0);

    $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    $fresh = $delivery->fresh();

    expect($payload['rows'][0]['outcome'])->toBe(RepairOutcome::Applied->value)
        ->and($fresh->status)->toBe('pending')
        ->and((int) $fresh->attempts)->toBe(0)
        ->and($fresh->event_id)->toBe($delivery->event_id)
        ->and($fresh->destination_revision)->toBe($delivery->destination_revision);
});

it('refuses suppressed, leased and not-dead identities and suppresses a revoked endpoint', function (): void {
    $redrive = app(DlqRedrive::class);
    $actor = ActorRef::of(type: 'operator', id: 'ops-redrive');
    $endpoint = redriveEndpoint();

    $suppressed = redriveDelivery($endpoint, [
        'event_id' => 'message.created:suppressed',
        'status' => 'suppressed',
        'failure_class' => SuppressionReason::EndpointRevoked->value,
    ]);
    $leased = redriveDelivery($endpoint, [
        'event_id' => 'message.created:leased',
        'status' => 'leased',
        'lease_token' => 'held',
        'lease_expires_at' => now()->addMinute(),
    ]);
    $pending = redriveDelivery($endpoint, [
        'event_id' => 'message.created:pending',
        'status' => 'pending',
        'attempts' => 1,
    ]);

    expect($redrive->apply([redriveIdentity($suppressed)], $actor)['rows'][0]['reason'])->toBe('suppressed')
        ->and($suppressed->fresh()->status)->toBe('suppressed')
        ->and($redrive->apply([redriveIdentity($leased)], $actor)['rows'][0]['reason'])->toBe('leased')
        ->and($leased->fresh()->status)->toBe('leased')
        ->and($redrive->apply([redriveIdentity($pending)], $actor)['rows'][0]['reason'])->toBe('not_dead')
        ->and($pending->fresh()->status)->toBe('pending');

    $revoked = redriveEndpoint(['url' => 'https://hooks.test/revoked', 'revoked_at' => now()]);
    $dead = redriveDelivery($revoked, [
        'event_id' => 'message.created:revoked',
        'destination_revision' => $revoked->getKey().':1',
    ]);
    $result = $redrive->apply([redriveIdentity($dead)], $actor);

    expect($result['rows'][0]['outcome'])->toBe(RepairOutcome::Suppressed->value)
        ->and($dead->fresh()->status)->toBe('suppressed')
        ->and($dead->fresh()->failure_class)->toBe(SuppressionReason::EndpointRevoked->value)
        ->and($dead->fresh()->event_id)->toBe('message.created:revoked');
});
