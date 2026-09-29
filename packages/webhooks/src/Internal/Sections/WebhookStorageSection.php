<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Webhooks\Internal\Settings\WebhookStorage;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Database\Eloquent\Model;

final class WebhookStorageSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-webhooks';
    }

    public function settingsClass(): string
    {
        return WebhookStorage::class;
    }

    public function compile(ConfigReader $config): WebhookStorage
    {
        $defaults = ['webhook_endpoints' => 'chatom_webhook_endpoints', 'webhook_deliveries' => 'chatom_webhook_deliveries'];
        $modelDefaults = ['webhook_endpoint' => WebhookEndpoint::class, 'webhook_delivery' => WebhookDelivery::class];
        $tables = $config->stringMap('table_names', $defaults);
        $models = $config->stringMap('models', $modelDefaults);
        foreach ($defaults as $key => $value) {
            if (! isset($tables[$key])) {
                $config->fail("table_names.{$key}", 'is required');
            }
        }
        foreach ($tables as $key => $value) {
            if (strlen($value) > 63 || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $value) !== 1) {
                $config->fail("table_names.{$key}", 'must be a SQL identifier of at most 63 characters');
            }
        }
        foreach ($modelDefaults as $key => $value) {
            if (! isset($models[$key])) {
                $config->fail("models.{$key}", 'is required');
            }
        }
        foreach ($models as $key => $class) {
            if (! is_a($class, Model::class, true)) {
                $config->fail("models.{$key}", 'must name an Eloquent model');
            }
        }

        /** @var array<string, class-string<Model>> $models */
        return new WebhookStorage($tables, $models);
    }
}
