<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Create, update, disable, revoke, and rotate an endpoint. Scope and URL
 * changes bump the destination revision so older deliveries are suppressed.
 */
final class EndpointAudience
{
    public function __construct(
        private readonly DeliveryGate $gate,
        private readonly WebhookEgress $egress,
        private readonly AuditRecorder $audits,
        private readonly WebhookDeliveryPolicy $policy,
    ) {}

    /**
     * @param  list<string>  $events
     * @param  list<string>|null  $dataAllowlist
     * @param  list<string>|null  $scopeAllowlist
     */
    public function create(
        string $url,
        array $events,
        string $secret,
        DeliveryScope $scope,
        ?string $space = null,
        ?string $storageConnection = null,
        ?array $dataAllowlist = null,
        ?array $scopeAllowlist = null,
        bool $allowPrivateNetwork = false,
    ): WebhookEndpoint {
        $this->assertEvents($events);
        $this->assertSecret($secret);
        $allowlist = $this->assertScope(
            scope: $scope,
            scopeAllowlist: $scopeAllowlist,
            allowPrivateNetwork: $allowPrivateNetwork,
        );
        $this->assertUrl(url: $url, allowPrivate: $allowPrivateNetwork && $scope === DeliveryScope::TrustedGlobal);

        $storageSpace = app(SpaceDefinitions::class)->get(SpaceId::from($space ?? 'default'));

        $endpoint = WebhookStorage::endpoint($storageSpace)->newQuery()->create([
            'url' => $url,
            'events' => $events,
            'data_allowlist' => $dataAllowlist,
            'signing_secret' => $secret,
            'secret_version' => 1,
            'is_active' => true,
            'revision' => 1,
            'space' => $space ?? 'default',
            'storage_connection' => $storageConnection,
            'delivery_scope' => $scope->value,
            'scope_allowlist' => $allowlist,
            'allow_cross_scope' => $scope === DeliveryScope::TrustedGlobal,
            'allow_private_network' => $allowPrivateNetwork && $scope === DeliveryScope::TrustedGlobal,
        ]);
        $this->auditEndpoint($endpoint, 'created');

        return $endpoint;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(WebhookEndpoint $endpoint, array $changes): WebhookEndpoint
    {
        $scope = isset($changes['delivery_scope'])
            ? DeliveryScope::from((string) $changes['delivery_scope'])
            : DeliveryScope::from((string) ($endpoint->delivery_scope ?? DeliveryScope::Storage->value));
        $events = $changes['events'] ?? $endpoint->events;
        $url = isset($changes['url']) ? (string) $changes['url'] : (string) $endpoint->url;
        $scopeAllowlist = array_key_exists('scope_allowlist', $changes)
            ? $changes['scope_allowlist']
            : $endpoint->scope_allowlist;
        $allowPrivate = array_key_exists('allow_private_network', $changes)
            ? (bool) $changes['allow_private_network']
            : (bool) $endpoint->allow_private_network;

        if (! is_array($events)) {
            throw new InvalidArgumentException('event_allowlist_required');
        }

        /** @var list<string> $events */
        $this->assertEvents($events);
        $allowlist = $this->assertScope(
            scope: $scope,
            scopeAllowlist: is_array($scopeAllowlist) ? $scopeAllowlist : null,
            allowPrivateNetwork: $allowPrivate,
        );
        $this->assertUrl(
            url: $url,
            allowPrivate: $allowPrivate && $scope === DeliveryScope::TrustedGlobal,
        );

        $endpoint->forceFill([
            'url' => $url,
            'events' => $events,
            'data_allowlist' => array_key_exists('data_allowlist', $changes)
                ? $changes['data_allowlist']
                : $endpoint->data_allowlist,
            'delivery_scope' => $scope->value,
            'scope_allowlist' => $allowlist,
            'allow_cross_scope' => $scope === DeliveryScope::TrustedGlobal,
            'allow_private_network' => $allowPrivate && $scope === DeliveryScope::TrustedGlobal,
            'storage_connection' => array_key_exists('storage_connection', $changes)
                ? $changes['storage_connection']
                : $endpoint->storage_connection,
            'space' => array_key_exists('space', $changes) ? $changes['space'] : $endpoint->space,
            'revision' => ((int) $endpoint->revision) + 1,
        ])->save();

        $updated = $endpoint->refresh();
        $this->auditEndpoint($updated, 'rescope');

        return $updated;
    }

    public function disable(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        $endpoint->forceFill(['is_active' => false])->save();
        $disabled = $endpoint->refresh();
        $this->auditEndpoint($disabled, 'disabled');

        return $disabled;
    }

    public function revoke(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        $endpoint->forceFill([
            'is_active' => false,
            'revoked_at' => now(),
        ])->save();
        $revoked = $endpoint->refresh();
        $this->auditEndpoint($revoked, 'revoked');

        return $revoked;
    }

    public function rotateSecret(WebhookEndpoint $endpoint, string $secret): WebhookEndpoint
    {
        $this->assertSecret($secret);
        $version = (int) ($endpoint->secret_version ?? 1);

        $endpoint->forceFill([
            'previous_signing_secret' => $endpoint->signing_secret,
            'previous_secret_version' => $version,
            'previous_secret_expires_at' => now()->addSeconds($this->policy->rotationWindowSeconds),
            'signing_secret' => $secret,
            'secret_version' => $version + 1,
            'revision' => ((int) $endpoint->revision) + 1,
        ])->save();

        return $endpoint->refresh();
    }

    private function auditEndpoint(WebhookEndpoint $endpoint, string $outcome): void
    {
        $this->audits->record(new AuditRecord(
            action: AuditAction::Endpoint,
            actor: ActorRef::of('system', 'endpoint'),
            target: [
                'endpoint_id' => (string) $endpoint->getKey(),
                'action' => $outcome,
            ],
            outcome: $outcome,
            occurredAt: new DateTimeImmutable,
        ));
    }

    /**
     * @param  list<string>  $events
     */
    private function assertEvents(array $events): void
    {
        if ($events === []) {
            throw new InvalidArgumentException('event_allowlist_required');
        }

        foreach ($events as $event) {
            if ($event === '') {
                throw new InvalidArgumentException('event_allowlist_required');
            }
        }
    }

    private function assertSecret(string $secret): void
    {
        if ($secret === '') {
            throw new InvalidArgumentException('secret_required');
        }
    }

    /**
     * @param  list<string>|null  $scopeAllowlist
     * @return list<string>|null
     */
    private function assertScope(DeliveryScope $scope, ?array $scopeAllowlist, bool $allowPrivateNetwork): ?array
    {
        if ($scope !== DeliveryScope::TrustedGlobal) {
            if ($allowPrivateNetwork) {
                throw new InvalidArgumentException('private_network_requires_trusted_global');
            }

            return null;
        }

        $finite = $this->gate->finiteAllowlist($scopeAllowlist);

        if ($finite === []) {
            throw new InvalidArgumentException('finite_scope_required');
        }

        return $finite;
    }

    private function assertUrl(string $url, bool $allowPrivate): void
    {
        $decision = $this->egress->inspect(url: $url, allowPrivate: $allowPrivate);

        if (! $decision->allowed) {
            throw new InvalidArgumentException((string) $decision->reason);
        }
    }
}
