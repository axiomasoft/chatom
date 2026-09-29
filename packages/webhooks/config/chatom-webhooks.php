<?php

declare(strict_types=1);
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;

return [
    'enabled' => true,
    'table_names' => [
        'webhook_endpoints' => 'chatom_webhook_endpoints',
        'webhook_deliveries' => 'chatom_webhook_deliveries',
    ],
    'models' => [
        'webhook_endpoint' => WebhookEndpoint::class,
        'webhook_delivery' => WebhookDelivery::class,
    ],
    'timeout' => env('CHATOM_WEBHOOK_TIMEOUT', 10),
    'lease_seconds' => env('CHATOM_WEBHOOK_LEASE_SECONDS', 40),
    'max_attempts' => env('CHATOM_WEBHOOK_MAX_ATTEMPTS', 5),
    'backoff' => [10, 30, 60, 300],
    'disable_after_failures' => env('CHATOM_WEBHOOK_DISABLE_AFTER', 10),
    'retention_days' => env('CHATOM_WEBHOOK_RETENTION_DAYS', 30),
    'replay_window_seconds' => env('CHATOM_WEBHOOK_REPLAY_WINDOW', 300),
    'rotation_window_seconds' => env('CHATOM_WEBHOOK_ROTATION_WINDOW', 86400),
    'max_redirects' => env('CHATOM_WEBHOOK_MAX_REDIRECTS', 3),
    'max_body_bytes' => env('CHATOM_WEBHOOK_MAX_BODY_BYTES', 262144),
];
