<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\DeliveryGate;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Internal\Services\WebhookEgress;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function redirectDeliver(string $url = 'https://hooks.test/receive'): WebhookDelivery
{
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
    app()->forgetInstance(WebhookEgress::class);
    app()->forgetInstance(DeliveryGate::class);

    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => $url,
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
        'delivery_scope' => 'storage',
        'revision' => 1,
        'secret_version' => 1,
    ]);
    $delivery = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'event_id' => 'evt-redirect',
        'destination_revision' => $endpoint->getKey().':'.$endpoint->revision,
        'payload' => ['message_id' => 'm-1'],
        'status' => 'pending',
        'attempts' => 0,
        'next_retry_at' => now(),
    ]);

    (new DeliverWebhook(deliveryId: (string) $delivery->getKey()))->handle(app(WebhookDispatcher::class));

    return $delivery->refresh();
}

it('defaults to following no redirect', function (): void {
    Http::fake(['https://hooks.test/*' => Http::response('', 307, ['Location' => '/next'])]);

    $delivery = redirectDeliver();

    expect($delivery->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('redirect_limit');
    Http::assertSentCount(1);
});

it('never replays the signed body on a 301, 302 or 303', function (int $status): void {
    ChatomConfig::set('chatom-webhooks.max_redirects', 3);
    Http::fake(['https://hooks.test/*' => Http::response('', $status, ['Location' => '/next'])]);

    $delivery = redirectDeliver();

    expect($delivery->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('redirect_denied');
    Http::assertSentCount(1);
})->with([301, 302, 303]);

it('refuses a cross-origin 307 and an https to http downgrade', function (string $location): void {
    ChatomConfig::set('chatom-webhooks.max_redirects', 3);
    Http::fake(['https://hooks.test/receive' => Http::response('', 307, ['Location' => $location])]);

    $delivery = redirectDeliver();

    expect($delivery->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('redirect_denied');
    Http::assertSentCount(1);
})->with([
    'other host' => 'https://other.test/hook',
    'other port' => 'https://hooks.test:8443/hook',
    'downgrade' => 'http://hooks.test/hook',
    'scheme-relative other host' => '//other.test/hook',
    'authority-less absolute reference' => 'https:hooks.test/hook',
]);

it('follows a same-origin 308 with the same body and signature', function (): void {
    ChatomConfig::set('chatom-webhooks.max_redirects', 1);
    Http::fake([
        'https://hooks.test/receive' => Http::response('', 308, ['Location' => '/moved']),
        'https://hooks.test/moved' => Http::response('', 200),
    ]);

    $delivery = redirectDeliver();
    $sent = Http::recorded()->map(fn (array $pair): Request => $pair[0])->values();

    expect($delivery->status)->toBe('delivered')
        ->and($sent)->toHaveCount(2)
        ->and($sent[1]->url())->toBe('https://hooks.test/moved')
        ->and($sent[1]->body())->toBe($sent[0]->body())
        ->and($sent[1]->header('webhook-signature'))->toBe($sent[0]->header('webhook-signature'));
});

it('resolves Location per RFC 3986', function (string $location, string $expected): void {
    ChatomConfig::set('chatom-webhooks.max_redirects', 1);
    Http::fake([
        'https://hooks.test/a/b/receive?x=1' => Http::response('', 307, ['Location' => $location]),
        '*' => Http::response('', 200),
    ]);

    $delivery = redirectDeliver('https://hooks.test/a/b/receive?x=1');
    $sent = Http::recorded()->map(fn (array $pair): Request => $pair[0])->values();

    expect($delivery->status)->toBe('delivered')
        ->and($sent[1]->url())->toBe($expected);
})->with([
    'relative path' => ['next', 'https://hooks.test/a/b/next'],
    'parent segment' => ['../next?y=2', 'https://hooks.test/a/next?y=2'],
    'dot segments to root' => ['../../../../next', 'https://hooks.test/next'],
    'absolute path' => ['/c/./d', 'https://hooks.test/c/d'],
    'query only' => ['?y=2', 'https://hooks.test/a/b/receive?y=2'],
    'fragment dropped' => ['/z#frag', 'https://hooks.test/z'],
    'same-origin absolute' => ['https://HOOKS.test:443/e', 'https://hooks.test/e'],
]);

it('follows a same-origin redirect on an IPv6 literal', function (string $location): void {
    ChatomConfig::set('chatom-webhooks.max_redirects', 1);
    Http::fake([
        'https://[2606:4700:4700::1111]/a' => Http::response('', 307, ['Location' => $location]),
        '*' => Http::response('', 200),
    ]);

    $delivery = redirectDeliver('https://[2606:4700:4700::1111]/a');

    expect($delivery->status)->toBe('delivered');
    Http::assertSentCount(2);
})->with([
    'relative' => '/next',
    'absolute' => 'https://[2606:4700:4700::1111]/next',
]);
