<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Outbox;

use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/** Declares the third-party outbox consumer. */
final class AcmeOutboxPlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(id: 'acme.outbox');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->outboxConsumerDefinition(new OutboxConsumerDefinition('acme.outbox', AcmeOutboxConsumer::class));
    }
}
