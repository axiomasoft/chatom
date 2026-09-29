<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Internal\Settings\LegacyRawConfig;

/** @internal P05.1 bridge; replaced by typed core sections in P05.2. */
final class LegacyRawSection implements ConfigSection
{
    private const array KEYS = ['route', 'actors', 'table_names', 'models', 'ids', 'drivers', 'presence', 'pagination', 'spaces', 'default_space', 'migrations', 'extra_data', 'messages', 'content_filters', 'pipeline', 'channel_types', 'nodes', 'idempotency', 'operations'];

    public function key(): string
    {
        return 'chatom';
    }

    public function settingsClass(): string
    {
        return LegacyRawConfig::class;
    }

    public function compile(ConfigReader $config): LegacyRawConfig
    {
        $raw = [];
        foreach (self::KEYS as $key) {
            $raw[$key] = $key === 'default_space' ? $config->nullableString($key) : $config->subtree($key);
        }

        return new LegacyRawConfig($raw);
    }
}
