<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Settings;

final readonly class ForumModerationSettings
{
    public function __construct(
        public int $defaultTrustLevel,
        public ?int $newMemberTrustLevel,
    ) {}

}
