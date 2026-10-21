<?php

declare(strict_types=1);

namespace Chatom\Plugins\Testing;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Plugins\Contracts\GraphView;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Internal\PluginGraphCompiler;

/** Uses the production compiler and cache without replacing their graph objects. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class PluginTesting
{
    /** @param list<class-string<Plugin>> $plugins */
    public static function compile(array $plugins): GraphView
    {
        return (new PluginGraphCompiler)->compile($plugins);
    }

    public static function cachePath(): string
    {
        return resolve(DefinitionsLoader::class)->cache()->path();
    }

    public static function cached(): GraphView
    {
        return resolve(DefinitionsLoader::class)->load()->plugins;
    }
}
