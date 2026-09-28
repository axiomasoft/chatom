<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Spaces\Panel;
use Chatom\Webhooks\Models\WebhookDelivery;
use Chatom\Webhooks\Models\WebhookEndpoint;

/** Resolve webhook models against the panel that owns their ledger. */
final class WebhookStorage
{
    public static function delivery(Panel $panel): WebhookDelivery
    {
        /** @var class-string<WebhookDelivery> $class */
        $class = $panel->model('webhook_delivery');
        $model = new $class;
        $model->setConnection($panel->connectionName());
        $model->setTable($panel->table('webhook_deliveries'));

        return $model;
    }

    public static function endpoint(Panel $panel): WebhookEndpoint
    {
        /** @var class-string<WebhookEndpoint> $class */
        $class = $panel->model('webhook_endpoint');
        $model = new $class;
        $model->setConnection($panel->connectionName());
        $model->setTable($panel->table('webhook_endpoints'));

        return $model;
    }
}
