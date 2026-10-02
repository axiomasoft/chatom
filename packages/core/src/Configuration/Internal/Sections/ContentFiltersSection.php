<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Internal\Settings\ContentFilterSettings;

final class ContentFiltersSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.content_filters';
    }

    public function settingsClass(): string
    {
        return ContentFilterSettings::class;
    }

    public function compile(ConfigReader $config): ContentFilterSettings
    {
        return new ContentFilterSettings($config->stringList('blocklist', [], doc: 'Case-insensitive substrings that reject a message body.'));
    }
}
