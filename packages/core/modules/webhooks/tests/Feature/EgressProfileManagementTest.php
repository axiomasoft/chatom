<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\EgressProfileDoctorSlice;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Chatom\Webhooks\Internal\Settings\EgressProfile;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Chatom\Webhooks\Tests\Fixtures\ProfileLedgerSpaceProvider;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::override([
        'chatom-webhooks.egress.profiles' => ['corp' => [
            'allowed_private_cidrs' => ['10.20.0.0/16'], 'allowed_hosts' => ['hooks.internal'],
        ]],
        'chatom-webhooks.max_redirects' => 1,
    ]);
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return $host === 'hooks.internal' ? ['10.20.1.5'] : ['93.184.216.34'];
        }
    });
});

function profileEndpoint(array $attributes = []): WebhookEndpoint
{
    return WebhookEndpoint::query()->create(array_merge([
        'space' => 'default', 'url' => 'https://hooks.test/hook', 'events' => ['message.created'],
        'signing_secret' => 'whsec_LCoWxS+h2JvUDAxCCgsTq8Yb0Nt0Me6WSKS+ZhO2zTE=', 'is_active' => true, 'revision' => 1,
        'delivery_scope' => 'trusted_global', 'scope_allowlist' => ['default'], 'allow_cross_scope' => true,
    ], $attributes));
}

function profileDelivery(WebhookEndpoint $endpoint): WebhookDelivery
{
    return WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(), 'event' => 'message.created', 'event_id' => 'profile-evt',
        'destination_revision' => $endpoint->getKey().':'.$endpoint->revision, 'payload' => [],
        'status' => 'pending', 'attempts' => 0, 'next_retry_at' => now(),
    ]);
}

it('denies profile assignment without an ability and makes no endpoint or audit write', function (): void {
    $endpoint = profileEndpoint();
    $before = resolve(AuditRecorder::class)->recorded();

    expect(fn () => resolve(EndpointAudience::class)->assignEgressProfile($endpoint, 'corp', ActorRef::of('user', 'owner')))
        ->toThrow(AuthorizationException::class);
    expect($endpoint->refresh()->egress_profile)->toBeNull()
        ->and($endpoint->revision)->toBe(1)
        ->and(resolve(AuditRecorder::class)->recorded())->toEqual($before);
});

it('checks the ability on the locked endpoint and records one profile transition', function (): void {
    $endpoint = profileEndpoint();
    Gate::define('chatom.webhooks.manage-egress', fn (?object $user, WebhookEndpoint $checked, ?string $profile): bool => $checked->getKey() === $endpoint->getKey() && $profile === 'corp');

    resolve(EndpointAudience::class)->assignEgressProfile($endpoint, 'corp', ActorRef::of('user', 'owner'));
    $records = resolve(AuditRecorder::class)->recorded();
    // MySQL JSON columns reorder object keys; compare the map by sorted keys.
    $target = $records[0]->target;
    ksort($target);

    expect($endpoint->egress_profile)->toBe('corp')->and($endpoint->revision)->toBe(2)
        ->and($records)->toHaveCount(1)->and($records[0]->outcome)->toBe('egress_profile_changed')
        ->and($target)->toBe(['endpoint_id' => (string) $endpoint->getKey(), 'from' => null, 'to' => 'corp'])
        ->and($records[0]->actor)->toEqual(ActorRef::of('user', 'owner'));

    // Ordinary endpoint changes cannot assign a profile.
    resolve(EndpointAudience::class)->update($endpoint, ['egress_profile' => 'public']);
    expect($endpoint->refresh()->egress_profile)->toBe('corp');
});

it('rolls the profile revision back if audit recording fails', function (): void {
    $endpoint = profileEndpoint();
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

    expect(fn () => resolve(EndpointAudience::class)->assignEgressProfile($endpoint, 'corp', ActorRef::of('system', 'cli'), operator: true))
        ->toThrow(RuntimeException::class, 'audit_unavailable');
    expect($endpoint->refresh()->egress_profile)->toBeNull()->and($endpoint->revision)->toBe(1);
});

it('updates stale snapshots against the current destination revision', function (): void {
    $endpoint = profileEndpoint();
    $stale = $endpoint->fresh();
    $audience = resolve(EndpointAudience::class);

    $audience->update($endpoint, ['url' => 'https://hooks.test/new']);
    $updated = $audience->update($stale, ['events' => ['message.updated']]);

    expect($updated)->toBe($stale)
        ->and($updated->revision)->toBe(3)
        ->and($updated->url)->toBe('https://hooks.test/new')
        ->and($updated->events)->toBe(['message.updated']);
});

it('checks a stale rescope against the currently assigned private profile', function (): void {
    $endpoint = profileEndpoint();
    $stale = $endpoint->fresh();
    $audience = resolve(EndpointAudience::class);
    $audience->assignEgressProfile($endpoint, 'corp', ActorRef::of('system', 'cli'), operator: true);
    $before = resolve(AuditRecorder::class)->recorded();

    expect(fn () => $audience->update($stale, ['delivery_scope' => 'storage']))
        ->toThrow(InvalidArgumentException::class, 'private_egress_requires_trusted_global');
    expect($endpoint->refresh()->revision)->toBe(2)
        ->and($endpoint->delivery_scope)->toBe('trusted_global')
        ->and($endpoint->egress_profile)->toBe('corp')
        ->and(resolve(AuditRecorder::class)->recorded())->toEqual($before);
});

it('rolls an ordinary endpoint update back if audit recording fails', function (): void {
    $endpoint = profileEndpoint();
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

    expect(fn () => resolve(EndpointAudience::class)->update($endpoint, ['url' => 'https://hooks.test/new']))
        ->toThrow(RuntimeException::class, 'audit_unavailable');
    expect($endpoint->refresh()->revision)->toBe(1)->and($endpoint->url)->toBe('https://hooks.test/hook');
});

it('assigns and clears profiles through the operator command with its audit actor', function (): void {
    $endpoint = profileEndpoint();
    $this->artisan('chatom:webhooks:egress-profile', ['endpoint' => $endpoint->getKey(), 'profile' => 'corp'])->assertExitCode(0);
    expect($endpoint->refresh()->egress_profile)->toBe('corp');
    $this->artisan('chatom:webhooks:egress-profile', ['endpoint' => $endpoint->getKey(), '--clear' => true])->assertExitCode(0);
    // Audit rows carry second-resolution timestamps, so row order is undefined on ties:
    // select the assign and clear records by their transition, not by position.
    $records = resolve(AuditRecorder::class)->recorded();
    $assigned = array_values(array_filter($records, static fn (AuditRecord $record): bool => ($record->target['to'] ?? null) === 'corp'));
    $cleared = array_values(array_filter($records, static fn (AuditRecord $record): bool => ($record->target['from'] ?? null) === 'corp'));

    expect($endpoint->refresh()->egress_profile)->toBeNull()->and($endpoint->revision)->toBe(3)
        ->and($records)->toHaveCount(2)->and($assigned)->toHaveCount(1)->and($cleared)->toHaveCount(1)
        ->and($assigned[0]->target['from'])->toBeNull()
        ->and($assigned[0]->actor)->toEqual(ActorRef::of('system', 'cli'))
        ->and($cleared[0]->actor)->toEqual(ActorRef::of('system', 'cli'))
        ->and($cleared[0]->target['to'])->toBeNull();
});

it('refuses unknown profiles and invalid command arguments without writes', function (): void {
    $endpoint = profileEndpoint();
    foreach ([['profile' => 'missing'], [], ['profile' => 'corp', '--clear' => true]] as $args) {
        $this->artisan('chatom:webhooks:egress-profile', ['endpoint' => $endpoint->getKey(), ...$args])->assertExitCode(1);
    }
    expect($endpoint->refresh()->revision)->toBe(1)->and(resolve(AuditRecorder::class)->recorded())->toBe([]);
});

it('suppresses unknown or untrusted private profiles before HTTP', function (array $changes, string $reason): void {
    Http::fake();
    $delivery = profileDelivery(profileEndpoint(['egress_profile' => 'corp', ...$changes]));
    new DeliverWebhook((string) $delivery->getKey())->handle(resolve(WebhookDispatcher::class));

    expect($delivery->refresh()->failure_class)->toBe($reason)->and($delivery->status)->toBe('suppressed');
    Http::assertNothingSent();
})->with([
    [['egress_profile' => 'missing'], 'egress_profile_unknown'],
    [['delivery_scope' => 'storage', 'allow_cross_scope' => false], 'scope_denied'],
    [['scope_allowlist' => ['*']], 'scope_denied'],
]);

it('denies private assignment unless the endpoint has trusted finite scope', function (): void {
    $endpoint = profileEndpoint(['scope_allowlist' => ['*']]);
    expect(fn () => resolve(EndpointAudience::class)->assignEgressProfile($endpoint, 'corp', ActorRef::of('system', 'cli'), operator: true))
        ->toThrow(InvalidArgumentException::class);
    expect($endpoint->refresh()->revision)->toBe(1)->and(resolve(AuditRecorder::class)->recorded())->toBe([]);
});

it('suppresses cross-origin redirects to metadata even with an assigned private profile', function (string $destination): void {
    Http::fake(['https://hooks.test/*' => Http::response('', 307, ['Location' => $destination])]);
    $delivery = profileDelivery(profileEndpoint(['egress_profile' => 'corp']));
    new DeliverWebhook((string) $delivery->getKey())->handle(resolve(WebhookDispatcher::class));

    expect($delivery->refresh()->failure_class)->toBe('redirect_denied')->and($delivery->status)->toBe('suppressed');
    Http::assertSentCount(1);
})->with([
    'https://169.254.169.254/latest/meta-data', 'https://168.63.129.16/', 'https://metadata.google.internal/',
    'https://[64:ff9b::a9fe:a9fe]/', 'https://[64:ff9b:1:a9fe:a9:fe00::]/', 'https://[2002:a9fe:a9fe::]/',
]);

it('doctor denies transition addresses even if a stale profile CIDR covers them', function (string $address): void {
    app()->instance(EgressProfiles::class, new EgressProfiles([
        'adversarial' => new EgressProfile('adversarial', ['::/0'], ['hooks.internal']),
    ]));
    app()->instance(DnsResolver::class, new class($address) implements DnsResolver
    {
        public function __construct(private string $address) {}

        public function resolve(string $host): array
        {
            return [$this->address];
        }
    });
    [$findings] = resolve(EgressProfileDoctorSlice::class)->slice(resolve(SpaceDefinitions::class)->get(SpaceId::from('default')));
    expect($findings)->toHaveCount(1)->and($findings[0]->severity)->toBe(Severity::Error);
})->with(['64:ff9b::a9fe:a9fe', '64:ff9b:1:a9fe:a9:fe00::', '2002:a9fe:a9fe::']);

it('checks profile DNS without disclosing resolved addresses and reports failures', function (array $answers, int $errors): void {
    app()->instance(DnsResolver::class, new class($answers) implements DnsResolver
    {
        public function __construct(private array $answers) {}

        public function resolve(string $host): array
        {
            return $this->answers;
        }
    });
    $space = resolve(SpaceDefinitions::class)->get(SpaceId::from('default'));
    [$findings] = resolve(EgressProfileDoctorSlice::class)->slice($space);
    expect($findings)->toHaveCount($errors);
    foreach ($findings as $finding) {
        expect($finding->severity)->toBe(Severity::Error);
        foreach ($answers as $answer) {
            expect($finding->message)->not->toContain($answer);
        }
    }
})->with([[['10.20.1.5'], 0], [['10.21.0.1'], 1], [['169.254.169.254'], 1], [[], 1], [['10.20.1.5', '93.184.216.34'], 1]]);

it('reports healthy egress when no profiles are configured', function (): void {
    ChatomConfig::set('chatom-webhooks.egress.profiles', []);
    [$findings, $facts] = resolve(EgressProfileDoctorSlice::class)->slice(resolve(SpaceDefinitions::class)->get(SpaceId::from('default')));
    expect($findings)->toBe([])->and($facts['profile_count'])->toBe(0);
});

it('assigns in the selected space ledger even when the subscription names a different space', function (): void {
    ChatomConfig::set('chatom.spaces', [ProfileLedgerSpaceProvider::class]);
    $space = resolve(SpaceDefinitions::class)->get(SpaceId::from('ledger'));
    (new SchemaFixtures)->migrate($space);
    $endpoint = WebhookStorage::endpoint($space)->newQuery()->create([
        'space' => 'default', 'url' => 'https://hooks.test/hook', 'events' => ['message.created'],
        'signing_secret' => 'whsec_tKhJxjdGr1SaiDPaqm32FaOub40Ov3WxsfECko4oUXo=', 'delivery_scope' => 'trusted_global',
        'scope_allowlist' => ['default'], 'is_active' => true, 'revision' => 1,
    ]);

    $this->artisan('chatom:webhooks:egress-profile', [
        'endpoint' => $endpoint->getKey(), 'profile' => 'corp', '--space' => 'ledger',
    ])->assertExitCode(0);
    expect($endpoint->refresh()->egress_profile)->toBe('corp')->and($endpoint->revision)->toBe(2)
        ->and(WebhookEndpoint::query()->count())->toBe(0)
        ->and(resolve(AuditRecorder::class)->recorded())->toHaveCount(1);
});
