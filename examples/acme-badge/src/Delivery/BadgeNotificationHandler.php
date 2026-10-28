<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Delivery;

use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory;

/** Configure services.acme_badge.url/revision. The host owns this trusted destination and its credentials. */
final readonly class BadgeNotificationHandler implements DeliveryHandler
{
    public function __construct(private Factory $http, private Repository $config) {}

    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        $url = $this->config->get('services.acme_badge.url');

        if (! is_string($url) || ! str_starts_with($url, 'https://')
            || $this->config->get('services.acme_badge.revision') !== $delivery->payload['destination_revision']) {
            return DeliveryResult::permanentFailure('BADGE_DESTINATION_UNAVAILABLE');
        }
        $this->http->timeout(10)->withHeaders(['Idempotency-Key' => $delivery->idempotencyKey])
            ->post($url, $delivery->payload['award'])->throw();

        return DeliveryResult::succeeded();
    }
}
