<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Composition;

use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Data\MessageContributorDefinition;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Registers a contributor that takes a core field name as its key. */
final class ReservedKeyContributorPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'acme.reserved-key');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->messageContributorDefinition(new MessageContributorDefinition('body', ReservedKeyContributor::class, ['body']));
    }
}
