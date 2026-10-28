<?php

declare(strict_types=1);

use Chatom\Audit\Contracts\AuditIds;
use Chatom\Audit\Data\AuditId;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Contracts\WebhookEndpoints;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\RegisterWebhookEndpoint;
use Chatom\Webhooks\Data\Secret;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Enums\WebhookEvent;
use Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return $host === 'private.test' ? ['10.0.0.7'] : ['93.184.216.34'];
        }
    });
});

function endpointsApi(): WebhookEndpoints
{
    return app(WebhookEndpoints::class);
}

it('uses the public audit identity port for endpoint lifecycle intents', function (): void {
    $ids = new class implements AuditIds
    {
        public int $calls = 0;

        public function generate(): AuditId
        {
            $this->calls++;

            return new AuditId('019a0000-0000-7000-8000-000000000046');
        }
    };
    app()->instance(AuditIds::class, $ids);

    endpointsApi()->register(new RegisterWebhookEndpoint('https://hooks.test/receive', [WebhookEvent::MessageCreated]));

    expect($ids->calls)->toBe(1)
        ->and(DB::table('chatom_audit_records')->sole()->id)->toBe('019a0000-0000-7000-8000-000000000046');
});

it('registers an endpoint and returns the generated secret once', function (): void {
    $issued = endpointsApi()->register(new RegisterWebhookEndpoint(
        url: 'https://hooks.test/receive',
        events: [WebhookEvent::MessageCreated, WebhookEvent::MemberAdded],
        dataAllowlist: ['message_id'],
    ));

    expect($issued->endpoint->url)->toBe('https://hooks.test/receive')
        ->and($issued->endpoint->events)->toBe([WebhookEvent::MessageCreated, WebhookEvent::MemberAdded])
        ->and($issued->endpoint->dataAllowlist)->toBe(['message_id'])
        ->and($issued->endpoint->space->value)->toBe('default')
        ->and($issued->endpoint->active)->toBeTrue()
        ->and($issued->endpoint->revokedAt)->toBeNull()
        ->and($issued->endpoint->secretVersion)->toBe(1)
        ->and($issued->secret->version())->toBe(1)
        ->and((string) $issued->secret)->toBe('[redacted]')
        ->and(json_encode($issued->endpoint))->not->toContain('whsec_');

    $stored = app(WebhookSecretStore::class)->current(SpaceId::from('default'), $issued->endpoint->id);
    expect($stored->equals($issued->secret))->toBeTrue();

    $row = WebhookEndpoint::query()->findOrFail($issued->endpoint->id->value);
    expect($row->events)->toBe(['message.created', 'member.added'])
        ->and($row->delivery_scope)->toBe('storage');
});

it('keeps a caller-provided secret', function (): void {
    $secret = Secret::fromString('whsec_'.base64_encode(str_repeat('k', 32)), 1);

    $issued = endpointsApi()->register(new RegisterWebhookEndpoint('https://hooks.test/receive', [WebhookEvent::ChannelCreated], secret: $secret));

    expect($issued->secret->equals($secret))->toBeTrue()
        ->and(app(WebhookSecretStore::class)->current(SpaceId::from('default'), $issued->endpoint->id)->equals($secret))->toBeTrue();
});

it('rejects destinations outside the public egress profile with a typed field error', function (string $url): void {
    try {
        endpointsApi()->register(new RegisterWebhookEndpoint($url, [WebhookEvent::MessageCreated]));
        $this->fail('expected InvalidCommandException');
    } catch (InvalidCommandException $exception) {
        expect($exception->context())->toBe(['command' => RegisterWebhookEndpoint::class, 'field' => 'url']);
    }

    expect(WebhookEndpoint::query()->count())->toBe(0);
})->with([
    'plain http' => 'http://hooks.test/receive',
    'private address' => 'https://private.test/receive',
    'userinfo' => 'https://user:pass@hooks.test/receive',
]);

it('validates the command before touching storage', function (array $events, ?array $allowlist): void {
    expect(fn () => new RegisterWebhookEndpoint('https://hooks.test/receive', $events, dataAllowlist: $allowlist))
        ->toThrow(InvalidCommandException::class);
})->with([
    'no events' => [[], null],
    'repeated event' => [[WebhookEvent::MessageCreated, WebhookEvent::MessageCreated], null],
    'empty allowlist' => [[WebhookEvent::MessageCreated], []],
    'blank allowlist key' => [[WebhookEvent::MessageCreated], ['']],
]);

it('finds endpoints only in their own space', function (): void {
    $issued = endpointsApi()->register(new RegisterWebhookEndpoint('https://hooks.test/receive', [WebhookEvent::MessageCreated]));
    $foreign = WebhookEndpoint::query()->create([
        'space' => 'tenant-b', 'url' => 'https://hooks.test/other', 'events' => ['message.created'],
        'signing_secret' => 'whsec_'.base64_encode(str_repeat('s', 32)), 'is_active' => true,
        'delivery_scope' => 'storage', 'revision' => 1, 'secret_version' => 1,
    ]);

    expect(endpointsApi()->find($issued->endpoint->id)?->url)->toBe('https://hooks.test/receive')
        ->and(endpointsApi()->find($issued->endpoint->id, SpaceId::from('default')))->not->toBeNull()
        ->and(endpointsApi()->find(WebhookEndpointId::from((string) $foreign->getKey())))->toBeNull()
        ->and(endpointsApi()->find(WebhookEndpointId::from('missing')))->toBeNull();
});

it('rotates the secret and keeps the previous one in the grace window', function (): void {
    $issued = endpointsApi()->register(new RegisterWebhookEndpoint('https://hooks.test/receive', [WebhookEvent::MessageCreated]));

    $rotated = endpointsApi()->rotateSecret($issued->endpoint->id);

    expect($rotated->secret->version())->toBe(2)
        ->and($rotated->endpoint->secretVersion)->toBe(2)
        ->and($rotated->secret->equals($issued->secret))->toBeFalse()
        ->and(app(WebhookSecretStore::class)->current(SpaceId::from('default'), $issued->endpoint->id)->equals($rotated->secret))->toBeTrue()
        ->and(app(WebhookSecretStore::class)->previous(SpaceId::from('default'), $issued->endpoint->id, new DateTimeImmutable)?->equals($issued->secret))->toBeTrue();
});

it('disables and revokes endpoints, keeping the first revocation time', function (): void {
    $id = endpointsApi()->register(new RegisterWebhookEndpoint('https://hooks.test/receive', [WebhookEvent::MessageCreated]))->endpoint->id;

    expect(endpointsApi()->disable($id)->active)->toBeFalse();

    $revoked = endpointsApi()->revoke($id);
    $this->travel(5)->minutes();
    $again = endpointsApi()->revoke($id);

    expect($revoked->revokedAt)->not->toBeNull()
        ->and($again->revokedAt?->getTimestamp())->toBe($revoked->revokedAt?->getTimestamp())
        ->and($again->active)->toBeFalse();
});

it('throws a typed exception for unknown endpoints', function (Closure $call, string $id): void {
    expect(fn () => $call(endpointsApi(), WebhookEndpointId::from($id)))->toThrow(UnknownWebhookEndpointException::class);
})->with([
    'rotate' => [fn (WebhookEndpoints $api, WebhookEndpointId $id) => $api->rotateSecret($id)],
    'disable' => [fn (WebhookEndpoints $api, WebhookEndpointId $id) => $api->disable($id)],
    'revoke' => [fn (WebhookEndpoints $api, WebhookEndpointId $id) => $api->revoke($id)],
])->with([
    'absent key' => '019a0000-0000-7000-8000-000000000000',
    'not a key' => 'missing',
]);

it('answers a value that cannot be a key as not found without querying', function (string $id): void {
    DB::enableQueryLog();

    expect(endpointsApi()->find(WebhookEndpointId::from($id)))->toBeNull()
        ->and(DB::getQueryLog())->toBe([]);
})->with(['not a uuid' => 'a/b', 'integer spelling' => '01']);

it('offers exactly the outbox event wire names', function (): void {
    expect(array_map(static fn (WebhookEvent $event): string => $event->value, WebhookEvent::cases()))
        ->toBe(array_map(static fn (OutboxEvent $event): string => $event->value, OutboxEvent::cases()));
});
