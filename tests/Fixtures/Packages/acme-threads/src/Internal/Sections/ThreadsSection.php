<?php

declare(strict_types=1);

namespace Acme\Threads\Internal\Sections;

use Acme\Threads\Internal\Settings\ThreadsSettings;
use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;

final class ThreadsSection implements ConfigSection
{
    public function key(): string
    {
        return 'acme-threads';
    }

    public function settingsClass(): string
    {
        return ThreadsSettings::class;
    }

    public function compile(ConfigReader $config): ThreadsSettings
    {
        return new ThreadsSettings(
            channelTypes: $config->stringList('channel_types', [], doc: 'Channel types whose messages get reply-tree nodes; the space of their owner must switch the acme_threads capability on.'),
        );
    }
}
