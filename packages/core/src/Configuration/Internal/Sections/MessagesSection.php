<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Configuration\Internal\Settings\MessageLimits;

/** Template for every P05.2/P05.3 section: one reader call per key, ranges from research/P05-design.md §3.4. */
final class MessagesSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.messages';
    }

    public function settingsClass(): string
    {
        return MessageLimits::class;
    }

    public function compile(ConfigReader $config): MessageLimits
    {
        return new MessageLimits(
            maxLength: $config->int('max_length', 4000, min: 1, max: 100_000, doc: 'Maximum derived plain-text body length (characters).'),
            maxNodes: $config->int('max_nodes', 5000, min: 1, max: 100_000, doc: 'Maximum number of nodes in a message-document (checked before the deep walk).'),
            maxContentBytes: $config->int('max_content_bytes', 65_536, min: 256, max: 16_777_216, doc: 'Maximum JSON-encoded content size in bytes (also the HTTP edge rule).'),
            maxDepth: $config->int('max_depth', 64, min: 1, max: 64, doc: 'Maximum nesting depth of a message-document (the frontend renders at most 64).'),
            unbounded: $config->unsafeBool('unsafe_unbounded', doc: 'Disable every message limit above. Unsafe: production requires chatom.unsafe.allow_in_production.'),
        );
    }
}
