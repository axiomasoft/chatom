<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Schema;

use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Webhooks\Internal\Schema\Steps\V1;
use Chatom\Webhooks\Internal\Schema\Steps\V2;

/** Webhook endpoints and deliveries of every space, next to the space outbox they fan out from. */
final class WebhooksSchemaComponent implements SchemaComponent
{
    public function id(): string
    {
        return 'webhooks';
    }

    public function tables(): array
    {
        return ['webhook_endpoints', 'webhook_deliveries'];
    }

    public function steps(): array
    {
        return [
            '2026_10_01_000201_create_webhook_endpoints' => V1\CreateWebhookEndpoints::class,
            '2026_10_01_000202_create_webhook_deliveries' => V1\CreateWebhookDeliveries::class,
            '2026_10_03_000203_replace_private_network_flag' => V2\ReplacePrivateNetworkFlag::class,
        ];
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return true;
    }
}
