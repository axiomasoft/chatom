<?php

declare(strict_types=1);

use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Internal\DatabaseAuditRecorder;
use Chatom\Audit\Internal\Services\RecordingAuditRecorder;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\Secret;
use Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookSignature;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('agrees with the verifier at the exact previous-key grace deadline', function (): void {
    $signature = app(WebhookSignature::class);
    $deadline = 1893456000;
    $mac = $signature->sign('first', '1', (string) $deadline, 'delivery', 'event', '1', '{}');
    $verify = static fn (int $now) => $signature->verify(
        $mac, '1', (string) $deadline, 'delivery', 'event', '1', '{}',
        'second', '2', 'first', '1', $deadline, $now, [],
    );
    expect($verify($deadline - 1)->accepted)->toBeTrue()
        ->and($verify($deadline)->accepted)->toBeFalse()
        ->and($verify($deadline)->reason)->toBe('unknown_key')
        ->and($verify($deadline + 1)->accepted)->toBeFalse();
});

it('keeps only the latest previous key and excludes the exact grace deadline', function (): void {
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default', 'url' => 'https://hooks.test/', 'events' => ['message.created'], 'signing_secret' => 'first',
        'secret_version' => 1, 'revision' => 1,
    ]);
    $store = app(WebhookSecretStore::class);
    $id = (string) $endpoint->getKey();
    $until = new DateTimeImmutable('2030-01-01T00:00:00Z');

    expect($store->current($id)->equals(Secret::fromString('first', 1)))->toBeTrue()
        ->and($store->previous($id, $until))->toBeNull()
        ->and($store->rotate($id, Secret::fromString('second', 99), $until))->toBe(2)
        ->and($store->current($id)->version())->toBe(2)
        ->and($store->previous($id, $until->modify('-1 second'))->reveal())->toBe('first')
        ->and($store->previous($id, $until))->toBeNull()
        ->and($store->previous($id, $until->modify('+1 second')))->toBeNull()
        ->and($store->rotate($id, Secret::fromString('third', 3), $until))->toBe(3)
        ->and($store->previous($id, $until->modify('-1 second'))->reveal())->toBe('second')
        ->and($store->previous($id, $until->modify('-1 second'))->version())->toBe(2);
});

it('refuses unknown endpoints for every store operation', function (): void {
    $store = app(WebhookSecretStore::class);
    expect(fn () => $store->current('missing'))->toThrow(UnknownWebhookEndpointException::class)
        ->and(fn () => $store->previous('missing', new DateTimeImmutable))->toThrow(UnknownWebhookEndpointException::class)
        ->and(fn () => $store->rotate('missing', Secret::fromString('next', 1), new DateTimeImmutable))->toThrow(UnknownWebhookEndpointException::class);
});

it('audits only the rotation identity and version and rolls back on audit failure', function (): void {
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default', 'url' => 'https://hooks.test/', 'events' => ['message.created'], 'signing_secret' => 'first',
        'secret_version' => 1, 'revision' => 1,
    ]);
    $audits = new RecordingAuditRecorder;
    app()->instance(AuditRecorder::class, $audits);
    app(EndpointAudience::class)->rotateSecret($endpoint, 'second');
    expect($audits->recorded()[0]->outcome)->toBe('secret_rotated')
        ->and($audits->recorded()[0]->target)->toBe(['endpoint_id' => (string) $endpoint->getKey(), 'version' => '2']);

    app()->instance(AuditRecorder::class, new class implements AuditRecorder
    {
        public function record(AuditRecord $record): void
        {
            throw new RuntimeException('audit_unavailable');
        }

        public function recorded(): array
        {
            return [];
        }
    });
    expect(fn () => app(EndpointAudience::class)->rotateSecret($endpoint, 'third'))->toThrow(RuntimeException::class, 'audit_unavailable');
    expect(app(WebhookSecretStore::class)->current((string) $endpoint->getKey())->reveal())->toBe('second')
        ->and($endpoint->refresh()->secret_version)->toBe(2);
});

it('persists the decimal rotation version on the default database recorder', function (): void {
    expect(DatabaseAuditRecorder::target([
        'endpoint_id' => 'ep',
        'version' => '2',
        'signing_secret' => 'second-secret',
    ]))->toBe(['endpoint_id' => 'ep', 'version' => '2'])
        ->and(DatabaseAuditRecorder::target([
            'endpoint_id' => 'ep',
            'version' => 'second-secret',
        ]))->toBe(['endpoint_id' => 'ep']);

    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default', 'url' => 'https://hooks.test/', 'events' => ['message.created'], 'signing_secret' => 'first',
        'secret_version' => 1, 'revision' => 1,
    ]);
    app()->instance(AuditRecorder::class, app(DatabaseAuditRecorder::class));
    app(EndpointAudience::class)->rotateSecret($endpoint, 'second-secret');

    $row = DB::table('chatom_audit_records')->where('outcome', 'secret_rotated')->sole();
    $target = json_decode((string) $row->target, true, 512, JSON_THROW_ON_ERROR);

    expect($target)->toBe([
        'endpoint_id' => (string) $endpoint->getKey(),
        'version' => '2',
    ])->and(json_encode($row))->not->toContain('second-secret');
});
