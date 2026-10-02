<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\Plugins;

use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Negative fixture: the registrar accepts class names, scalars and value objects only, never a Closure. */
final class ClosureRegistrar implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('acme.closure', 'acme/closure');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->stage(static fn (): bool => true);
        $registrar->routes(static fn (): bool => true);
    }
}
