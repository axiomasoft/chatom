<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Outbox;

use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Declares the third-party outbox consumer. */
final class AcmeOutboxPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'acme.outbox');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->outboxConsumer(AcmeOutboxConsumer::class);
    }
}
