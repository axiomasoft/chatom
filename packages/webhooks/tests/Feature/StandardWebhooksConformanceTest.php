<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\ContractSchema;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use StandardWebhooks\Exception\WebhookVerificationException;
use StandardWebhooks\Webhook;

uses(RefreshDatabase::class);

it('delivers reference-verifiable envelopes with dual signatures until the exact grace deadline', function (): void {
    ChatomConfig::set('chatom-webhooks.max_redirects', 1);
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
    $audience = app(EndpointAudience::class);
    $endpoint = $audience->create(url: 'https://hooks.test/events', events: ['message.created']);
    $old = app(WebhookSecretStore::class)->current(SpaceId::from('default'), WebhookEndpointId::from((string) $endpoint->getKey()));
    $audience->rotateSecret($endpoint);
    $current = app(WebhookSecretStore::class)->current(SpaceId::from('default'), WebhookEndpointId::from((string) $endpoint->getKey()));
    expect($old->equals($current))->toBeFalse();
    $captured = [];
    Http::fake(function (Request $request) use (&$captured) {
        $captured[] = $request;

        return count($captured) % 2 === 1
            ? Http::response('', 307, ['Location' => '/redirected'])
            : Http::response('', 200);
    });
    $deliver = function () use ($endpoint): void {
        $delivery = WebhookDelivery::query()->create([
            'endpoint_id' => $endpoint->getKey(), 'event' => 'message.created', 'event_id' => 'evt-conformance',
            'destination_revision' => $endpoint->getKey().':'.$endpoint->revision,
            'payload' => ['id' => 'm-1', 'channel_id' => 'c-1', 'sender' => ['type' => 'user', 'id' => 'u-1'], 'type' => 'text'],
            'status' => 'pending', 'attempts' => 0, 'next_retry_at' => now(),
        ]);
        (new DeliverWebhook((string) $delivery->getKey()))->handle(app(WebhookDispatcher::class));
        expect($delivery->refresh()->status)->toBe('delivered');
        $delivery->delete();
    };
    $deliver();
    $headers = static fn (Request $r): array => [
        'webhook-id' => $r->header('webhook-id')[0],
        'webhook-timestamp' => $r->header('webhook-timestamp')[0],
        'webhook-signature' => $r->header('webhook-signature')[0],
    ];
    foreach ($captured as $request) {
        $body = (new Webhook($current->reveal()))->verify($request->body(), $headers($request));
        expect((new Webhook($old->reveal()))->verify($request->body(), $headers($request)))->toBe($body)
            ->and($body['id'])->toBe('evt-conformance')
            ->and($request->header('Content-Type')[0])->toBe('application/cloudevents+json; charset=utf-8');
        ContractSchema::assertFile(dirname(__DIR__, 3).'/core/resources/contracts/events/envelope.json', $body);
        ContractSchema::assertFile(dirname(__DIR__, 3).'/core/resources/contracts/events/message.created.json', $body['data']);
    }
    expect($captured[0]->body())->toBe($captured[1]->body())
        ->and($headers($captured[0]))->toBe($headers($captured[1]));
    $request = $captured[0];
    $verifier = new Webhook($current->reveal());
    expect(fn () => $verifier->verify($request->body().' ', $headers($request)))->toThrow(WebhookVerificationException::class)
        ->and(fn () => $verifier->verify($request->body(), array_replace($headers($request), ['webhook-timestamp' => (string) (time() - 301)])))->toThrow(WebhookVerificationException::class)
        ->and(fn () => $verifier->verify($request->body(), array_replace($headers($request), ['webhook-id' => 'other'])))->toThrow(WebhookVerificationException::class)
        ->and(fn () => (new Webhook('whsec_'.base64_encode(random_bytes(32))))->verify($request->body(), $headers($request)))->toThrow(WebhookVerificationException::class);
    // Negative control: signing the serialized key instead of decoded bytes must fail.
    $wrong = 'v1,'.base64_encode(hash_hmac('sha256', implode('.', [$headers($request)['webhook-id'], $headers($request)['webhook-timestamp'], $request->body()]), $current->reveal(), true));
    expect(fn () => $verifier->verify($request->body(), array_replace($headers($request), ['webhook-signature' => $wrong])))->toThrow(WebhookVerificationException::class);

    $endpoint->forceFill(['previous_secret_expires_at' => now()])->save();
    $deliver();
    $last = $captured[2];
    expect(explode(' ', $headers($last)['webhook-signature']))->toHaveCount(1)
        ->and(fn () => (new Webhook($old->reveal()))->verify($last->body(), $headers($last)))->toThrow(WebhookVerificationException::class);
    expect((new Webhook($current->reveal()))->verify($last->body(), $headers($last))['id'])->toBe('evt-conformance');
});
