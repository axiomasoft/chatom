<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;

final class WebhooksSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-webhooks';
    }

    public function settingsClass(): string
    {
        return WebhookDeliveryPolicy::class;
    }

    public function compile(ConfigReader $config): WebhookDeliveryPolicy
    {
        $timeout = $config->int('timeout', 10, 1, 120);
        $lease = $config->int('lease_seconds', 40, 2, 3600);

        if ($lease <= $timeout) {
            $config->fail('lease_seconds', 'must be greater than timeout');
        }

        return new WebhookDeliveryPolicy(
            enabled: $config->bool('enabled', true),
            timeout: $timeout,
            leaseSeconds: $lease,
            maxAttempts: $config->int('max_attempts', 5, 1, 100),
            backoff: $config->intList('backoff', [10, 30, 60, 300], 1, 86_400),
            disableAfterFailures: $config->int('disable_after_failures', 10, 1, 1000),
            retentionDays: $config->int('retention_days', 30, 1, 3650),
            replayWindowSeconds: $config->int('replay_window_seconds', 300, 1, 3600),
            rotationWindowSeconds: $config->int('rotation_window_seconds', 86_400, 60, 2_592_000),
            maxRedirects: $config->int('max_redirects', 3, 0, 10),
            maxBodyBytes: $config->int('max_body_bytes', 262_144, 1024, 16_777_216),
        );
    }
}
