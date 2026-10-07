<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Jobs;

use Chatom\Actors\Data\ActorRef;
use Chatom\Events\EventEnvelope;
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
use Chatom\Webhooks\Internal\Support\StoredValue;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Throwable;
use TypeError;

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

        $endpoint = WebhookStorage::endpoint(resolve(SpaceDefinitions::class)->get(SpaceId::from($this->spaceId)))
            ->newQuery()->find($delivery->endpoint_id);

        if (! $endpoint instanceof WebhookEndpoint) {
            return;
        }

        $attempts = resolve(WebhookDeliveryAttempt::class);
        $token = $attempts->claim(delivery: $delivery);

        if ($token === null) {
            return;
        }

        $gate = resolve(DeliveryGate::class);
        $denial = $gate->denial(delivery: $delivery, endpoint: $endpoint);

        if ($denial !== null) {
            $attempts->suppress(delivery: $delivery, token: $token, reason: $denial);

            return;
        }

        $body = $this->body(delivery: $delivery, endpoint: $endpoint);

        if (strlen($body) > resolve(WebhookDeliveryPolicy::class)->maxBodyBytes) {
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
        $resourceRevision = isset($payload['__resource_revision']) ? StoredValue::integer($payload['__resource_revision']) : null;
        $channelPosition = isset($payload['__channel_position']) ? StoredValue::integer($payload['__channel_position']) : null;
        $actorData = $payload['__actor'] ?? null;
        $actor = null;

        if (is_array($actorData)) {
            $type = $actorData['type'] ?? null;
            $id = $actorData['id'] ?? null;

            if (! is_string($type) || (! is_string($id) && ! is_int($id))) {
                throw new TypeError('Invalid stored webhook actor.');
            }
            $actor = ActorRef::of($type, $id);
        }
        $time = is_string($payload['__time'] ?? null) ? $payload['__time'] : $delivery->created_at?->toISOString();
        $subject = isset($payload['channel_id']) ? 'channels/'.StoredValue::string($payload['channel_id']) : null;
        unset($payload['__resource_revision'], $payload['__channel_position'], $payload['__actor'], $payload['__time'], $payload['event_id']);
        $projected = resolve(PayloadAudience::class)->project(
            payload: $payload,
            allowlist: is_array($endpoint->data_allowlist) ? $endpoint->data_allowlist : null,
        );

        return json_encode(EventEnvelope::wrap(
            wireKey: $delivery->event,
            id: ($delivery->event_id ?? ''),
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
        $url = StoredValue::string($decision->url);
        $host = StoredValue::string($decision->host);
        $port = (int) $decision->port;
        $pin = StoredValue::string($decision->pin);
        $redirects = 0;
        $limit = resolve(WebhookDeliveryPolicy::class)->maxRedirects;
        $gate = resolve(DeliveryGate::class);
        $at = now()->toDateTimeImmutable();
        $endpointId = StoredValue::string($endpoint->getKey());
        $store = resolve(WebhookSecretStore::class);
        $current = $store->current($endpointId);
        $headers = [
            'webhook-id' => StoredValue::string($delivery->event_id),
            'webhook-timestamp' => (string) $at->getTimestamp(),
            'webhook-signature' => resolve(WebhookSignature::class)->header(
                current: $current,
                previous: $store->previous($endpointId, $at),
                id: StoredValue::string($delivery->event_id),
                timestamp: $at->getTimestamp(),
                body: $body,
            ),
            'chatom-delivery-id' => StoredValue::string($delivery->getKey()),
            'chatom-endpoint-revision' => ($delivery->destination_revision ?? ($endpointId.':'.$endpoint->revision)),
            'chatom-key-version' => (string) $current->version(),
        ];

        while (true) {
            $response = $this->post(
                body: $body,
                headers: $headers,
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
            $host = StoredValue::string($hop->host);
            $port = (int) $hop->port;
            $pin = StoredValue::string($hop->pin);
        }
    }

    /** @param array<string, string> $headers */
    private function post(
        string $body,
        array $headers,
        string $url,
        string $host,
        int $port,
        string $pin,
    ): Response {
        return Http::timeout(resolve(WebhookDeliveryPolicy::class)->timeout)
            ->withOptions([
                'allow_redirects' => false,
                'curl' => [
                    CURLOPT_RESOLVE => [
                        (str_contains($host, ':') ? '['.$host.']' : $host).':'.$port.':'
                            .(str_contains($pin, ':') ? '['.$pin.']' : $pin),
                    ],
                ],
            ])
            ->withHeaders($headers)
            ->withBody($body, 'application/cloudevents+json; charset=utf-8')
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
            'is_active' => $failures < resolve(WebhookDeliveryPolicy::class)->disableAfterFailures,
        ])->save();
    }

    private function isTerminal(WebhookDelivery $delivery): bool
    {
        return in_array($delivery->status, ['delivered', 'dead', 'suppressed'], true);
    }

    private function resolveDelivery(): ?WebhookDelivery
    {
        return WebhookStorage::delivery(resolve(SpaceDefinitions::class)->get(SpaceId::from($this->spaceId)))
            ->newQuery()->find($this->deliveryId);
    }
}
