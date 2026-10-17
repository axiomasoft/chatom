<?php

declare(strict_types=1);

use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Contracts\WebhookEndpoints;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
});

/** @return array<string, mixed> */
function webhookCommandJson(string $command, array $arguments = []): array
{
    expect(Artisan::call($command, [...$arguments, '--json' => true]))->toBe(0);

    return json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
}

it('registers an endpoint and prints the secret once', function (): void {
    $registered = webhookCommandJson('chatom:webhooks:register', ['url' => 'https://hooks.test/receive', 'events' => ['message.created']]);

    expect($registered['secret'])->toStartWith('whsec_')
        ->and($registered['url'])->toBe('https://hooks.test/receive')
        ->and($registered['events'])->toBe(['message.created'])
        ->and($registered['space'])->toBe('default')
        ->and($registered['active'])->toBeTrue();

    $stored = app(WebhookSecretStore::class)->current(SpaceId::from('default'), WebhookEndpointId::from($registered['id']));
    expect($stored->reveal())->toBe($registered['secret']);

    $this->artisan('chatom:webhooks:register', ['url' => 'https://hooks.test/other', 'events' => ['message.created']])
        ->expectsOutputToContain('whsec_')
        ->expectsOutputToContain('shown once')
        ->assertExitCode(0);
});

it('rejects an invalid registration', function (): void {
    $this->artisan('chatom:webhooks:register', ['url' => 'https://hooks.test/receive', 'events' => ['no.such.event']])->assertExitCode(1);
    expect(WebhookEndpoint::query()->count())->toBe(0);
});

it('shows and lists endpoints without any secret', function (): void {
    $registered = webhookCommandJson('chatom:webhooks:register', ['url' => 'https://hooks.test/receive', 'events' => ['message.created']]);

    $shown = webhookCommandJson('chatom:webhooks:show', ['endpoint' => $registered['id']]);
    expect($shown)->not->toHaveKey('secret')
        ->and($shown['id'])->toBe($registered['id'])
        ->and($shown['secret_version'])->toBe(1);

    $page = webhookCommandJson('chatom:webhooks:list');
    expect($page['data'])->toHaveCount(1)
        ->and($page['next_cursor'])->toBeNull()
        ->and(json_encode($page))->not->toContain($registered['secret']);

    Artisan::call('chatom:webhooks:show', ['endpoint' => $registered['id']]);
    expect(Artisan::output())->not->toContain($registered['secret']);
});

it('pages the list with a limit and a cursor', function (): void {
    $ids = [];

    foreach (['a', 'b', 'c'] as $path) {
        $ids[] = webhookCommandJson('chatom:webhooks:register', ['url' => "https://hooks.test/{$path}", 'events' => ['message.created']])['id'];
    }
    sort($ids);

    $first = webhookCommandJson('chatom:webhooks:list', ['--limit' => 2]);
    expect(array_column($first['data'], 'id'))->toBe([$ids[0], $ids[1]])
        ->and($first['next_cursor'])->toBe($ids[1]);

    $second = webhookCommandJson('chatom:webhooks:list', ['--limit' => 2, '--cursor' => $first['next_cursor']]);
    expect(array_column($second['data'], 'id'))->toBe([$ids[2]])
        ->and($second['next_cursor'])->toBeNull();
});

it('reports an endpoint of another space as not found', function (): void {
    $registered = webhookCommandJson('chatom:webhooks:register', ['url' => 'https://hooks.test/hook', 'events' => ['message.created']]);
    $endpoint = WebhookEndpoint::query()->findOrFail($registered['id']);
    $endpoint->forceFill(['space' => 'other'])->save();

    foreach (['show', 'rotate', 'disable'] as $name) {
        $this->artisan("chatom:webhooks:{$name}", ['endpoint' => (string) $endpoint->getKey()])
            ->expectsOutputToContain('endpoint_not_found')
            ->assertExitCode(1);
    }

    expect(webhookCommandJson('chatom:webhooks:list')['data'])->toBe([]);
});

it('rotates the secret and keeps the previous one for the rotation window', function (): void {
    $registered = webhookCommandJson('chatom:webhooks:register', ['url' => 'https://hooks.test/receive', 'events' => ['message.created']]);
    $rotated = webhookCommandJson('chatom:webhooks:rotate', ['endpoint' => $registered['id']]);
    $id = WebhookEndpointId::from($registered['id']);

    expect($rotated['secret'])->toStartWith('whsec_')->not->toBe($registered['secret'])
        ->and($rotated['secret_version'])->toBe(2);

    $store = app(WebhookSecretStore::class);
    expect($store->current(SpaceId::from('default'), $id)->reveal())->toBe($rotated['secret'])
        ->and($store->previous(SpaceId::from('default'), $id, new DateTimeImmutable)?->reveal())->toBe($registered['secret']);
});

it('disables an endpoint so that it is no longer active', function (): void {
    $registered = webhookCommandJson('chatom:webhooks:register', ['url' => 'https://hooks.test/receive', 'events' => ['message.created']]);

    $this->artisan('chatom:webhooks:disable', ['endpoint' => $registered['id']])->assertExitCode(0);

    expect(app(WebhookEndpoints::class)->find(WebhookEndpointId::from($registered['id']))?->active)->toBeFalse()
        ->and(webhookCommandJson('chatom:webhooks:show', ['endpoint' => $registered['id']])['active'])->toBeFalse();
});
