<?php

declare(strict_types=1);

namespace Chatom\Errors\Enums;

use Chatom\Attributes\Api;

/**
 * Stable core error codes (wire `code`). Adding a case is MINOR; renaming or removing one is MAJOR.
 * Excerpt — the executor keeps every existing core case (research/P04-design.md §3.6) and adds the P04 ones.
 */
#[Api(since: '1.0')]
enum ErrorCode: string
{
    case ChannelNotFound = 'channel_not_found';
    case InvalidCommand = 'invalid_command';
    case UnknownActorType = 'unknown_actor_type';
    case ActorNotFound = 'actor_not_found';
    case StaleRevision = 'stale_revision';
    // … every other core case of §3.6 …

    public function category(): ErrorCategory
    {
        return match ($this) {
            self::ChannelNotFound, self::ActorNotFound => ErrorCategory::NotFound,
            self::InvalidCommand, self::UnknownActorType => ErrorCategory::Invalid,
            self::StaleRevision => ErrorCategory::PreconditionFailed,
        };
    }
}
