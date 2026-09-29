<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Enums\Internal\SuppressionReason;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;

/**
 * Rechecks the current endpoint before any HTTP attempt. A revision, disable,
 * revocation, or scope change suppresses the snapshotted delivery.
 */
final class DeliveryGate
{
    public function __construct(
        private readonly WebhookEgress $egress,
    ) {}

    public function denial(WebhookDelivery $delivery, WebhookEndpoint $endpoint): ?string
    {
        if ($endpoint->revoked_at !== null) {
            return SuppressionReason::EndpointRevoked->value;
        }

        if (! $endpoint->is_active) {
            return SuppressionReason::EndpointDisabled->value;
        }

        $snapshot = $delivery->destination_revision;
        $current = $endpoint->getKey().':'.(int) ($endpoint->revision ?? 1);

        if (is_string($snapshot) && $snapshot !== '' && $snapshot !== $current) {
            return SuppressionReason::DestinationRevised->value;
        }

        if (! in_array($delivery->event, $endpoint->events, true)) {
            return SuppressionReason::EventUnsubscribed->value;
        }

        if (! $this->scopeAllows($endpoint)) {
            return SuppressionReason::ScopeDenied->value;
        }

        return null;
    }

    public function scopeAllows(WebhookEndpoint $endpoint): bool
    {
        $scope = (string) ($endpoint->delivery_scope ?? DeliveryScope::Storage->value);

        if ($scope === DeliveryScope::TrustedGlobal->value) {
            return $this->finiteAllowlist($endpoint->scope_allowlist) !== [];
        }

        return ! (bool) $endpoint->allow_cross_scope;
    }

    /**
     * @return list<string>
     */
    public function finiteAllowlist(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $ids = [];

        foreach ($raw as $id) {
            if (! is_string($id) || $id === '' || $id === '*' || str_contains($id, '*')) {
                return [];
            }

            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    public function egress(WebhookEndpoint $endpoint): EgressDecision
    {
        $trusted = (string) ($endpoint->delivery_scope ?? '') === DeliveryScope::TrustedGlobal->value
            && (bool) $endpoint->allow_private_network
            && $this->finiteAllowlist($endpoint->scope_allowlist) !== [];

        return $this->egress->inspect(url: (string) $endpoint->url, allowPrivate: $trusted);
    }
}
