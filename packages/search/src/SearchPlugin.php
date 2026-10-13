<?php

declare(strict_types=1);

namespace Chatom\Search;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Search\Internal\Drivers\DatabaseDriverFactory;

/** The search drivers and HTTP routes. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class SearchPlugin implements Plugin
{
    public const string ID = 'chatom.search';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, package: 'axiomasoft/chatom-search');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->driver('search', 'database', DatabaseDriverFactory::class, default: true)
            ->routes(__DIR__.'/../routes/api.php');
    }
}
