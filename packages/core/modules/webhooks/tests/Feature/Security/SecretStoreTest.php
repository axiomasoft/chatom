<?php

declare(strict_types=1);

use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Internal\DatabaseAuditRecorder;
use Chatom\Audit\Internal\Services\RecordingAuditRecorder;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\Secret;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('keeps only the latest previous key and excludes the exact grace deadline', function (): void {
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default', 'url' => 'https://hooks.test/', 'events' => ['message.created'], 'signing_secret' => 'whsec_p5N7ZLjKpY8Dchu2us9ceMsjX+vg5wsbhM2ZVBRhoI4=',
        'secret_version' => 1, 'revision' => 1,
    ]);
    $store = app(WebhookSecretStore::class);
    $id = WebhookEndpointId::from((string) $endpoint->getKey());
    $until = new DateTimeImmutable('2030-01-01T00:00:00Z');

    expect($store->current(SpaceId::from('default'), $id)->equals(Secret::fromString('whsec_p5N7ZLjKpY8Dchu2us9ceMsjX+vg5wsbhM2ZVBRhoI4=', 1)))->toBeTrue()
        ->and($store->previous(SpaceId::from('default'), $id, $until))->toBeNull()
        ->and($store->rotate(SpaceId::from('default'), $id, Secret::fromString('whsec_FjZ6rLZ6SgF8jairlWgsyzkIY3gPcRTdoKDgxVZEx8Q=', 99), $until))->toBe(2)
        ->and($store->current(SpaceId::from('default'), $id)->version())->toBe(2)
        ->and($store->previous(SpaceId::from('default'), $id, $until->modify('-1 second'))->reveal())->toBe('whsec_p5N7ZLjKpY8Dchu2us9ceMsjX+vg5wsbhM2ZVBRhoI4=')
        ->and($store->previous(SpaceId::from('default'), $id, $until))->toBeNull()
        ->and($store->previous(SpaceId::from('default'), $id, $until->modify('+1 second')))->toBeNull()
        ->and($store->rotate(SpaceId::from('default'), $id, Secret::fromString('whsec_semTJFBb0y2g4fhdz14ZoJ2wSB6KFfYsQesyAwSo6Sc=', 3), $until))->toBe(3)
        ->and($store->previous(SpaceId::from('default'), $id, $until->modify('-1 second'))->reveal())->toBe('whsec_FjZ6rLZ6SgF8jairlWgsyzkIY3gPcRTdoKDgxVZEx8Q=')
        ->and($store->previous(SpaceId::from('default'), $id, $until->modify('-1 second'))->version())->toBe(2);
});

it('refuses unknown endpoints for every store operation', function (): void {
    $store = app(WebhookSecretStore::class);
    expect(fn () => $store->current(SpaceId::from('default'), WebhookEndpointId::from('missing')))->toThrow(UnknownWebhookEndpointException::class)
        ->and(fn () => $store->previous(SpaceId::from('default'), WebhookEndpointId::from('missing'), new DateTimeImmutable))->toThrow(UnknownWebhookEndpointException::class)
        ->and(fn () => $store->rotate(SpaceId::from('default'), WebhookEndpointId::from('missing'), Secret::fromString('whsec_xsHJqchUPx5M2YAGTPFiXuthqQcDskZP/wOfIWglCLM=', 1), new DateTimeImmutable))->toThrow(UnknownWebhookEndpointException::class);
});

it('audits only the rotation identity and version and rolls back on audit failure', function (): void {
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default', 'url' => 'https://hooks.test/', 'events' => ['message.created'], 'signing_secret' => 'whsec_p5N7ZLjKpY8Dchu2us9ceMsjX+vg5wsbhM2ZVBRhoI4=',
        'secret_version' => 1, 'revision' => 1,
    ]);
    $audits = new RecordingAuditRecorder;
    app()->instance(AuditRecorder::class, $audits);
    app(EndpointAudience::class)->rotateSecret($endpoint, 'whsec_FjZ6rLZ6SgF8jairlWgsyzkIY3gPcRTdoKDgxVZEx8Q=');
    expect($audits->recorded()[0]->outcome)->toBe('secret_rotated')
        ->and($audits->recorded()[0]->target)->toBe(['endpoint_id' => (string) $endpoint->getKey(), 'version' => '2']);

    app()->instance(AuditRecorder::class, new class implements AuditRecorder
    {
        public function record(AuditRecord $record): void
        {
            throw new RuntimeException('whsec_saEjaXtGjzrGzZogdFK+xwTdjdHXF57/MVrFvu3+OEo=');
        }

        public function recorded(): array
        {
            return [];
        }
    });
    expect(fn () => app(EndpointAudience::class)->rotateSecret($endpoint, 'whsec_semTJFBb0y2g4fhdz14ZoJ2wSB6KFfYsQesyAwSo6Sc='))->toThrow(RuntimeException::class, 'whsec_saEjaXtGjzrGzZogdFK+xwTdjdHXF57/MVrFvu3+OEo=');
    expect(app(WebhookSecretStore::class)->current(SpaceId::from('default'), WebhookEndpointId::from((string) $endpoint->getKey()))->reveal())->toBe('whsec_FjZ6rLZ6SgF8jairlWgsyzkIY3gPcRTdoKDgxVZEx8Q=')
        ->and($endpoint->refresh()->secret_version)->toBe(2);
});

it('persists the decimal rotation version on the default database recorder', function (): void {
    expect(DatabaseAuditRecorder::target([
        'endpoint_id' => 'ep',
        'version' => '2',
        'signing_secret' => 'whsec_CucPoETPEKD8OIe4X+NnWsxiCn0V5Yjl8fR+iyd4fl8=',
    ]))->toBe(['endpoint_id' => 'ep', 'version' => '2'])
        ->and(DatabaseAuditRecorder::target([
            'endpoint_id' => 'ep',
            'version' => 'whsec_CucPoETPEKD8OIe4X+NnWsxiCn0V5Yjl8fR+iyd4fl8=',
        ]))->toBe(['endpoint_id' => 'ep']);

    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default', 'url' => 'https://hooks.test/', 'events' => ['message.created'], 'signing_secret' => 'whsec_p5N7ZLjKpY8Dchu2us9ceMsjX+vg5wsbhM2ZVBRhoI4=',
        'secret_version' => 1, 'revision' => 1,
    ]);
    app()->instance(AuditRecorder::class, app(DatabaseAuditRecorder::class));
    app(EndpointAudience::class)->rotateSecret($endpoint, 'whsec_CucPoETPEKD8OIe4X+NnWsxiCn0V5Yjl8fR+iyd4fl8=');

    $row = DB::table('chatom_audit_records')->where('outcome', 'secret_rotated')->sole();
    $target = json_decode((string) $row->target, true, 512, JSON_THROW_ON_ERROR);

    // A JSON column does not keep the order of the keys (MySQL sorts them), so the content is what is compared.
    expect($target)->toEqual([
        'endpoint_id' => (string) $endpoint->getKey(),
        'version' => '2',
    ])->and(json_encode($row))->not->toContain('whsec_CucPoETPEKD8OIe4X+NnWsxiCn0V5Yjl8fR+iyd4fl8=');
});
