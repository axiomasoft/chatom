<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Settings;

final readonly class ForumSettings
{
    /** @param list<string> $forumModes */
    public function __construct(
        public string $space,
        public ?string $connection,
        public string $channelType,
        public string $creatorRole,
        public array $forumModes,
        public string $forumMode,
    ) {}

}
