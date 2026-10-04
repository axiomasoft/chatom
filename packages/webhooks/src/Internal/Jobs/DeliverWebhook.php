<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Jobs;

use Chatom\Actors\Data\ActorRef;
use Chatom\Events\EventEnvelope;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Internal\Services\DeliveryGate;
use Chatom\Webhooks\Internal\Services\EgressDecision;
use Chatom\Webhooks\Internal\Services\PayloadAudience;
use Chatom\Webhooks\Internal\Services\WebhookDeliveryAttempt;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Internal\Services\WebhookSignature;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Delivers one WebhookDelivery after a current-policy recheck. Policy refusal
 * is suppressed. Transport failure stays retryable. The relay owns retries.
 */
final class DeliverWebhook implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        private readonly string $deliveryId,
        private readonly string $spaceId = 'default',
    ) {}

    public function handle(WebhookDispatcher $dispatcher): void
    {
        unset($dispatcher);

        $delivery = $this->resolveDelivery();

        if (! $delivery instanceof WebhookDelivery || $this->isTerminal(delivery: $delivery)) {
            return;
        }

        $endpoint = WebhookStorage::endpoint(app(SpaceDefinitions::class)->get(SpaceId::from($this->spaceId)))
            ->newQuery()->find($delivery->endpoint_id);

        if (! $endpoint instanceof WebhookEndpoint) {
            return;
        }

        $attempts = app(WebhookDeliveryAttempt::class);
        $token = $attempts->claim(delivery: $delivery);

        if ($token === null) {
            return;
        }

        $gate = app(DeliveryGate::class);
        $denial = $gate->denial(delivery: $delivery, endpoint: $endpoint);

        if ($denial !== null) {
            $attempts->suppress(delivery: $delivery, token: $token, reason: $denial);

            return;
        }

        $body = $this->body(delivery: $delivery, endpoint: $endpoint);

        if (strlen($body) > app(WebhookDeliveryPolicy::class)->maxBodyBytes) {
            $attempts->suppress(delivery: $delivery, token: $token, reason: 'payload_too_large');

            return;
        }

        $decision = $gate->egress(endpoint: $endpoint);

        if (! $decision->allowed || $decision->url === null) {
            $attempts->suppress(
                delivery: $delivery,
                token: $token,
                reason: $decision->reason ?? 'address_denied',
            );

            return;
        }

        try {
            $response = $this->send(delivery: $delivery, endpoint: $endpoint, body: $body, decision: $decision);
        } catch (Throwable) {
            $recorded = $attempts->ackFailure(
                delivery: $delivery,
                token: $token,
                failureClass: 'transport',
                error: 'webhook_transport_failed',
            );

            if ($recorded) {
                $this->penalizeIfDead(delivery: $delivery, endpoint: $endpoint);
            }

            return;
        }

        if ($response instanceof EgressDecision) {
            $attempts->suppress(
                delivery: $delivery,
                token: $token,
                reason: $response->reason ?? 'redirect_denied',
            );

            return;
        }

        if ($response->successful()) {
            $recorded = $attempts->ackSuccess(delivery: $delivery, token: $token);

            if ($recorded) {
                $endpoint->forceFill([
                    'last_triggered_at' => now(),
                    'failure_count' => 0,
                ])->save();
            }

            return;
        }

        $recorded = $attempts->ackFailure(
            delivery: $delivery,
            token: $token,
            failureClass: 'http',
            error: "HTTP {$response->status()}",
        );

        if ($recorded) {
            $this->penalizeIfDead(delivery: $delivery, endpoint: $endpoint);
        }
    }

    private function body(WebhookDelivery $delivery, WebhookEndpoint $endpoint): string
    {
        $payload = $delivery->payload;
        $resourceRevision = isset($payload['__resource_revision']) ? (int) $payload['__resource_revision'] : null;
        $channelPosition = isset($payload['__channel_position']) ? (int) $payload['__channel_position'] : null;
        $actorData = $payload['__actor'] ?? null;
        $actor = is_array($actorData) ? ActorRef::of($actorData['type'], $actorData['id']) : null;
        $time = is_string($payload['__time'] ?? null) ? $payload['__time'] : $delivery->created_at?->toISOString();
        $subject = isset($payload['channel_id']) ? 'channels/'.$payload['channel_id'] : null;
        unset($payload['__resource_revision'], $payload['__channel_position'], $payload['__actor'], $payload['__time'], $payload['event_id']);
        $projected = app(PayloadAudience::class)->project(
            payload: $payload,
            allowlist: is_array($endpoint->data_allowlist) ? $endpoint->data_allowlist : null,
        );
        $family = app(EventFamilyRegistry::class)->findWire($delivery->event);

        if ($family === null || ! $family->webhook) {
            return (string) json_encode(EventEnvelope::sharedData($projected), JSON_THROW_ON_ERROR);
        }

        return (string) json_encode(EventEnvelope::wrap(
            wireKey: $delivery->event,
            id: (string) ($delivery->event_id ?? ''),
            data: $projected,
            space: $this->spaceId,
            actor: $actor,
            subject: $subject,
            time: $time,
            revision: $resourceRevision,
            position: $channelPosition,
        ), JSON_THROW_ON_ERROR);
    }

    private function send(
        WebhookDelivery $delivery,
        WebhookEndpoint $endpoint,
        string $body,
        EgressDecision $decision,
    ): Response|EgressDecision {
        $url = (string) $decision->url;
        $host = (string) $decision->host;
        $port = (int) $decision->port;
        $pin = (string) $decision->pin;
        $redirects = 0;
        $limit = app(WebhookDeliveryPolicy::class)->maxRedirects;
        $gate = app(DeliveryGate::class);

        while (true) {
            $response = $this->post(
                delivery: $delivery,
                endpoint: $endpoint,
                body: $body,
                url: $url,
                host: $host,
                port: $port,
                pin: $pin,
            );

            if (! $this->isRedirect($response)) {
                return $response;
            }

            $redirects++;

            if ($redirects > $limit) {
                return EgressDecision::deny('redirect_limit');
            }

            $location = $response->header('Location');

            if ($location === '') {
                return EgressDecision::deny('redirect_denied');
            }

            $next = $this->absoluteUrl(current: $url, location: $location);
            $hop = $gate->egress(endpoint: $endpoint, url: $next);

            if (! $hop->allowed || $hop->url === null) {
                return EgressDecision::deny($hop->reason ?? 'redirect_denied');
            }

            $url = $hop->url;
            $host = (string) $hop->host;
            $port = (int) $hop->port;
            $pin = (string) $hop->pin;
        }
    }

    private function post(
        WebhookDelivery $delivery,
        WebhookEndpoint $endpoint,
        string $body,
        string $url,
        string $host,
        int $port,
        string $pin,
    ): Response {
        $timestamp = (string) now()->getTimestamp();
        $secret = app(WebhookSecretStore::class)->current((string) $endpoint->getKey());
        $keyVersion = (string) $secret->version();
        $eventId = (string) ($delivery->event_id ?? '');
        $destination = (string) ($delivery->destination_revision ?? ($endpoint->getKey().':'.$endpoint->revision));
        $signature = app(WebhookSignature::class)->sign(
            secret: $secret->reveal(),
            keyVersion: $keyVersion,
            timestamp: $timestamp,
            deliveryId: (string) $delivery->getKey(),
            eventId: $eventId,
            destinationRevision: $destination,
            body: $body,
        );

        return Http::timeout(app(WebhookDeliveryPolicy::class)->timeout)
            ->withOptions([
                'allow_redirects' => false,
                'curl' => [
                    CURLOPT_RESOLVE => [
                        (str_contains($host, ':') ? '['.$host.']' : $host).':'.$port.':'
                            .(str_contains($pin, ':') ? '['.$pin.']' : $pin),
                    ],
                ],
            ])
            ->withHeaders([
                'Content-Type' => 'application/json',
                'X-Chatom-Event' => $delivery->event,
                'X-Chatom-Signature' => $signature,
                'X-Chatom-Timestamp' => $timestamp,
                'X-Chatom-Delivery-Id' => (string) $delivery->getKey(),
                'X-Chatom-Event-Id' => $eventId,
                'X-Chatom-Key-Version' => $keyVersion,
                'X-Chatom-Destination' => $destination,
            ])
            ->withBody($body, 'application/json')
            ->post($url);
    }

    private function isRedirect(Response $response): bool
    {
        return in_array($response->status(), [301, 302, 303, 307, 308], true);
    }

    private function absoluteUrl(string $current, string $location): string
    {
        if (str_starts_with($location, 'https://') || str_starts_with($location, 'http://')) {
            return $location;
        }

        $parts = parse_url($current);
        $origin = 'https://'.($parts['host'] ?? '');

        if (isset($parts['port'])) {
            $origin .= ':'.$parts['port'];
        }

        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        return $origin.'/'.$location;
    }

    private function penalizeIfDead(WebhookDelivery $delivery, WebhookEndpoint $endpoint): void
    {
        $delivery->refresh();

        if ($delivery->status === 'dead') {
            $this->penalizeEndpoint(endpoint: $endpoint);
        }
    }

    private function penalizeEndpoint(WebhookEndpoint $endpoint): void
    {
        $failures = $endpoint->failure_count + 1;

        $endpoint->forceFill([
            'failure_count' => $failures,
            'is_active' => $failures < app(WebhookDeliveryPolicy::class)->disableAfterFailures,
        ])->save();
    }

    private function isTerminal(WebhookDelivery $delivery): bool
    {
        return in_array($delivery->status, ['delivered', 'dead', 'suppressed'], true);
    }

    private function resolveDelivery(): ?WebhookDelivery
    {
        return WebhookStorage::delivery(app(SpaceDefinitions::class)->get(SpaceId::from($this->spaceId)))
            ->newQuery()->find($this->deliveryId);
    }
}
