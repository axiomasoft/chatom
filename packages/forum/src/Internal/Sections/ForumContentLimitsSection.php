<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Forum\Internal\Settings\ForumContentLimits;

final class ForumContentLimitsSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-forum.moderation.content_limits';
    }

    public function settingsClass(): string
    {
        return ForumContentLimits::class;
    }

    public function compile(ConfigReader $config): ForumContentLimits
    {
        return new ForumContentLimits(
            belowTrustLevel: $config->int('below_trust_level', 10, 0, 1000),
            maxLinks: $config->nullableInt('max_links', null, 0, 1000),
            maxMentions: $config->nullableInt('max_mentions', null, 0, 1000),
        );
    }
}
