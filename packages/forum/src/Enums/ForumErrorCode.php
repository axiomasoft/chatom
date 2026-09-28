<?php

declare(strict_types=1);

namespace Chatom\Forum\Enums;

use Chatom\Attributes\Api;
use Chatom\Errors\Enums\ErrorCategory;

#[Api(since: '1.0')]
enum ForumErrorCode: string
{
    case SpaceMisconfigured = 'forum.space_misconfigured';

    public function category(): ErrorCategory
    {
        return match ($this) {
            self::SpaceMisconfigured => ErrorCategory::Internal,
        };
    }
}
