<?php

declare(strict_types=1);

namespace Chatom\Attachments\Enums;

use Chatom\Attributes\Api;
use Chatom\Errors\Enums\ErrorCategory;

#[Api(since: '1.0')]
enum AttachmentsErrorCode: string
{
    case TooLarge = 'attachments.too_large';
    case Disabled = 'attachments.disabled';

    public function category(): ErrorCategory
    {
        return match ($this) {
            self::TooLarge => ErrorCategory::TooLarge,
            self::Disabled => ErrorCategory::Invalid,
        };
    }
}
