<?php

declare(strict_types=1);

namespace Chatom\Search\Internal;

use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Search\Internal\Drivers\DatabaseDriverFactory;

/** The search driver; core registers it always. Its HTTP endpoint loads only through `chatom.route.endpoints`. */
final class SearchPlugin implements Plugin
{
    public const string ID = 'chatom.search';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID);
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->driver(DriverKind::Search, 'database', DatabaseDriverFactory::class, default: true);
    }
}
