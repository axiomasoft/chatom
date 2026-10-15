<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Enums;

use Chatom\Attributes\Api;
use Chatom\Errors\Enums\ErrorCategory;

#[Api(since: '1.0')]
enum VoiceMessageErrorCode: string
{
    case ProbeUnavailable = 'voice_message.probe_unavailable';

    public function category(): ErrorCategory
    {
        return match ($this) {
            self::ProbeUnavailable => ErrorCategory::Unavailable,
        };
    }
}
