<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Jobs;

use Chatom\Actors\Data\ActorRef;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Plugins\Contracts\GraphView;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Concerns\CapturesTenantContext;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Enums\Internal\WebhookDeliveryStatus;
use Chatom\Webhooks\Internal\Services\DeliveryGate;
use Chatom\Webhooks\Internal\Services\EgressDecision;
use Chatom\Webhooks\Internal\Services\PayloadAudience;
use Chatom\Webhooks\Internal\Services\SharedIntegrationPayload;
use Chatom\Webhooks\Internal\Services\WebhookDeliveryAttempt;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Internal\Services\WebhookSignature;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Chatom\Webhooks\WebhooksPlugin;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Packman\Attributes\Internal;
use Throwable;
use TypeError;

/**
 * Delivers one WebhookDelivery after a current-policy recheck. Policy refusal
 * is suppressed. Transport failure stays retryable. The relay owns retries.
 * The job carries ids and the tenant it was dispatched in, never a model.
 */
#[Internal]
final class DeliverWebhook implements ShouldQueue
{
    use CapturesTenantContext;
    use InteractsWithQueue;
    use Queueable;

    private readonly string $spaceId;

    public function __construct(
        private readonly string $deliveryId,
        SpaceId|string $space = 'default',
    ) {
        // Stored as the string a job queued before the SpaceId contract carries, so in-flight payloads still run.
        $this->spaceId = (string) (is_string($space) ? SpaceId::from($space) : $space);
        $this->captureTenantContext();
    }

    private function space(): SpaceId
    {
        return SpaceId::from($this->spaceId);
    }

    public function handle(WebhookDispatcher $dispatcher): void
    {
        $this->verifyTenantContext();
        unset($dispatcher);

        // Queued while the package was registered, handled after it was unregistered. The job ends without an
        // effect; the delivery stays pending in its table for the retry once the module runs again.
        if (! in_array(WebhooksPlugin::class, Plugins::registered(app()), true)) {
            return;
        }

        // Disabled plugins have no compiled models. Preserve the queued delivery until the plugin is enabled again.
        if (! in_array(WebhooksPlugin::ID, resolve(GraphView::class)->order, true)) {
            return;
        }

        $delivery = $this->resolveDelivery();

        if (! $delivery instanceof WebhookDelivery || $this->isTerminal(delivery: $delivery)) {
            return;
        }

        $endpoint = WebhookStorage::endpoint(resolve(SpaceDefinitions::class)->get($this->space()))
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

        try {
            $body = $this->body(delivery: $delivery, endpoint: $endpoint);
        } catch (Throwable) {
            // A stored payload that cannot be projected is not a transport attempt. Fence its
            // terminal outcome now rather than repeatedly reclaiming the same poisoned payload.
            $attempts->suppress(delivery: $delivery, token: $token, reason: 'payload_invalid');

            return;
        }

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
                $endpoint->newQuery()->whereKey($endpoint->getKey())->update([
                    'last_triggered_at' => now(),
                    'failure_count' => 0,
                ]);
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

        if (isset($payload['__integration'], $payload['envelope'])) {
            $family = resolve(EventFamilyRegistry::class)->requireWire($delivery->event);
            $envelope = resolve(SharedIntegrationPayload::class)->project($family, $this->space(), $payload,
                is_array($endpoint->data_allowlist) ? $endpoint->data_allowlist : null);

            return json_encode($envelope, JSON_THROW_ON_ERROR);
        }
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
        $family = resolve(EventFamilyRegistry::class)->requireWire($delivery->event);
        $projected = resolve(PayloadAudience::class)->project(
            family: $family,
            payload: $payload,
            allowlist: is_array($endpoint->data_allowlist) ? $endpoint->data_allowlist : null,
        );

        return json_encode(resolve(EventEnvelopeFactory::class)->wrap(
            wireKey: $family,
            id: ($delivery->event_id ?? ''),
            data: $projected,
            space: $this->spaceId,
            actor: $actor,
            subject: $subject,
            time: $time,
            revision: $resourceRevision,
            position: $channelPosition,
        )->toArray(), JSON_THROW_ON_ERROR);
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
        $currentEndpoint = $endpoint->newQuery()->find($endpoint->getKey());
        $denial = $this->currentDenial($delivery, $endpoint, $currentEndpoint, $gate);

        if ($denial !== null) {
            return EgressDecision::deny($denial);
        }

        $at = now()->toDateTimeImmutable();
        $endpointId = StoredValue::string($endpoint->getKey());
        $endpointRef = WebhookEndpointId::from($endpointId);
        $store = resolve(WebhookSecretStore::class);
        $current = $store->current($this->space(), $endpointRef);
        $headers = [
            'webhook-id' => StoredValue::string($delivery->event_id),
            'webhook-timestamp' => (string) $at->getTimestamp(),
            'webhook-signature' => resolve(WebhookSignature::class)->header(
                current: $current,
                previous: $store->previous($this->space(), $endpointRef, $at),
                id: StoredValue::string($delivery->event_id),
                timestamp: $at->getTimestamp(),
                body: $body,
            ),
            'chatom-delivery-id' => StoredValue::string($delivery->getKey()),
            'chatom-endpoint-revision' => ($delivery->destination_revision ?? ($endpointId.':'.$endpoint->revision)),
            'chatom-key-version' => (string) $current->version(),
        ];

        while (true) {
            // DNS, host secret stores and redirects may outlive the endpoint grant used to prepare this request.
            $currentEndpoint = $endpoint->newQuery()->find($endpoint->getKey());
            $denial = $this->currentDenial($delivery, $endpoint, $currentEndpoint, $gate);

            if ($denial !== null) {
                return EgressDecision::deny($denial);
            }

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

            $status = $response->status();

            // 301/302/303 would re-send the signed body to a place the owner never configured.
            if (! in_array($status, [307, 308], true)) {
                return EgressDecision::deny('redirect_denied');
            }

            $redirects++;

            if ($redirects > $limit) {
                return EgressDecision::deny('redirect_limit');
            }

            $location = $response->header('Location');

            if ($location === '') {
                return EgressDecision::deny('redirect_denied');
            }

            $next = $this->resolveReference(base: $url, reference: $location);

            if ($next === null || $this->origin($next) === null || $this->origin($next) !== $this->origin($url)) {
                return EgressDecision::deny('redirect_denied');
            }

            $currentEndpoint = $endpoint->newQuery()->find($endpoint->getKey());
            $denial = $this->currentDenial($delivery, $endpoint, $currentEndpoint, $gate);

            if ($denial !== null || ! $currentEndpoint instanceof WebhookEndpoint) {
                return EgressDecision::deny($denial ?? 'endpoint_revoked');
            }

            $hop = $gate->egress(endpoint: $currentEndpoint, url: $next);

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
        $options = [
            'allow_redirects' => false,
            // An omitted proxy option falls through to HTTPS_PROXY. The proxy resolves the
            // hostname itself, so CURLOPT_RESOLVE would no longer be the connection.
            'proxy' => '',
        ];

        // A literal address is already the URL curl will open. CURLOPT_RESOLVE cannot
        // express [ipv6]:port:[ipv6], and curl 8 rejects that entry before the POST.
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $options['curl'] = [
                CURLOPT_RESOLVE => [
                    $host.':'.$port.':'.(str_contains($pin, ':') ? '['.$pin.']' : $pin),
                ],
            ];
        }

        return Http::timeout(resolve(WebhookDeliveryPolicy::class)->timeout)
            ->withOptions($options)
            ->withHeaders($headers)
            ->withBody($body, 'application/cloudevents+json; charset=utf-8')
            ->post($url);
    }

    private function isRedirect(Response $response): bool
    {
        return in_array($response->status(), [301, 302, 303, 307, 308], true);
    }

    /** scheme://host:port with the default port made explicit, or null for a URL without both. */
    private function origin(string $url): ?string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => null,
        };

        return $port === null ? null : $scheme.'://'.strtolower($parts['host']).':'.$port;
    }

    /** RFC 3986 section 5.2.2 reference resolution; a fragment is never sent, so it is dropped. */
    private function resolveReference(string $base, string $reference): ?string
    {
        $baseParts = parse_url($base);
        $refParts = parse_url($reference);

        if (! is_array($baseParts) || ! is_array($refParts) || ! isset($baseParts['scheme'], $baseParts['host'])) {
            return null;
        }

        $authority = static function (array $parts): string {
            $userinfo = isset($parts['user']) ? $parts['user'].(isset($parts['pass']) ? ':'.$parts['pass'] : '').'@' : '';
            $host = $parts['host'];

            // parse_url keeps the brackets of an IPv6 literal in the host.
            return $userinfo.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
        };

        if (isset($refParts['scheme'])) {
            if (! isset($refParts['host'])) {
                return null;
            }

            $scheme = $refParts['scheme'];
            $auth = $authority($refParts);
            $path = $this->removeDotSegments($refParts['path'] ?? '');
            $query = $refParts['query'] ?? null;
        } elseif (isset($refParts['host'])) {
            $scheme = $baseParts['scheme'];
            $auth = $authority($refParts);
            $path = $this->removeDotSegments($refParts['path'] ?? '');
            $query = $refParts['query'] ?? null;
        } else {
            $scheme = $baseParts['scheme'];
            $auth = $authority($baseParts);
            $refPath = $refParts['path'] ?? '';

            if ($refPath === '') {
                $path = $baseParts['path'] ?? '';
                $query = $refParts['query'] ?? ($baseParts['query'] ?? null);
            } else {
                $query = $refParts['query'] ?? null;

                if (str_starts_with($refPath, '/')) {
                    $path = $this->removeDotSegments($refPath);
                } else {
                    $basePath = $baseParts['path'] ?? '';
                    $merged = $basePath === '' ? '/'.$refPath : substr($basePath, 0, (int) strrpos($basePath, '/') + 1).$refPath;
                    $path = $this->removeDotSegments($merged);
                }
            }
        }

        return $scheme.'://'.$auth.$path.($query !== null ? '?'.$query : '');
    }

    /** RFC 3986 section 5.2.4. */
    private function removeDotSegments(string $path): string
    {
        $output = [];
        $segments = explode('/', $path);
        $last = count($segments) - 1;

        foreach ($segments as $index => $segment) {
            if ($segment === '.' || $segment === '..') {
                if ($segment === '..' && count($output) > 1) {
                    array_pop($output);
                }

                if ($index === $last) {
                    $output[] = '';
                }

                continue;
            }

            $output[] = $segment;
        }

        $result = implode('/', $output);

        return str_starts_with($path, '/') && ! str_starts_with($result, '/') ? '/'.$result : $result;
    }

    private function currentDenial(
        WebhookDelivery $delivery,
        WebhookEndpoint $snapshotEndpoint,
        mixed $currentEndpoint,
        DeliveryGate $gate,
    ): ?string {
        if (! $currentEndpoint instanceof WebhookEndpoint) {
            return 'endpoint_revoked';
        }

        $denial = $gate->denial(delivery: $delivery, endpoint: $currentEndpoint);

        if ($denial !== null) {
            return $denial;
        }

        if (($currentEndpoint->revision ?? 1) !== ($snapshotEndpoint->revision ?? 1)
            || $currentEndpoint->url !== $snapshotEndpoint->url
            || $currentEndpoint->egress_profile !== $snapshotEndpoint->egress_profile) {
            return 'destination_revised';
        }

        return null;
    }

    private function penalizeIfDead(WebhookDelivery $delivery, WebhookEndpoint $endpoint): void
    {
        $delivery->refresh();

        if ($delivery->status === WebhookDeliveryStatus::Dead->value) {
            $this->penalizeEndpoint(endpoint: $endpoint);
        }
    }

    private function penalizeEndpoint(WebhookEndpoint $endpoint): void
    {
        $current = $endpoint->newQuery()->find($endpoint->getKey());

        if (! $current instanceof WebhookEndpoint) {
            return;
        }

        // Never write is_active true: a disable or revoke that landed after this read must stay off.
        $current->newQuery()->whereKey($current->getKey())->increment('failure_count');
        $current->newQuery()->whereKey($current->getKey())
            ->where('failure_count', '>=', resolve(WebhookDeliveryPolicy::class)->disableAfterFailures)
            ->update(['is_active' => false]);
    }

    private function isTerminal(WebhookDelivery $delivery): bool
    {
        return in_array($delivery->status, WebhookDeliveryStatus::values(WebhookDeliveryStatus::Delivered, WebhookDeliveryStatus::Dead, WebhookDeliveryStatus::Suppressed), true);
    }

    private function resolveDelivery(): ?WebhookDelivery
    {
        return WebhookStorage::delivery(resolve(SpaceDefinitions::class)->get($this->space()))
            ->newQuery()->find($this->deliveryId);
    }
}
