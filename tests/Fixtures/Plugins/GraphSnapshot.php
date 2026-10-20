<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins;

use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Plugins\Internal\CompiledPluginGraph;

final class GraphSnapshot
{
    public static function encode(CompiledPluginGraph $graph): string
    {
        $encoded = (new DefinitionsCodec)->encode($graph);
        // The cache fingerprint and checkout location are inputs, not compiled contributions.
        $encoded['a']['key'] = 'fixture';

        return json_encode(self::paths($encoded), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    private static function paths(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::paths(...), $value);
        }

        return is_string($value) ? str_replace(dirname(__DIR__, 3).'/', '<root>/', $value) : $value;
    }
}
