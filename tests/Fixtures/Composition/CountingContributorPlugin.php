<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Composition;

use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Registers a message contributor that counts its hydrate() calls. */
final class CountingContributorPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'acme.counting');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->messageContributor(CountingContributor::class);
    }
}
