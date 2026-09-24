<?php

declare(strict_types=1);

namespace Chatom\Operations;

use Chatom\Enums\Members\ReadMarkTransitionCode;
use Chatom\Models\Members\ChannelMember;

/**
 * Typed outcome of advancing a membership read watermark (P05.5).
 */
final readonly class ReadWatermarkAdvanceResult
{
    public function __construct(
        public ReadMarkTransitionCode $code,
        public ?ChannelMember $member = null,
        public ?string $lastReadMessageId = null,
    ) {}

    public static function unchanged(ChannelMember $member): self
    {
        return new self(code: ReadMarkTransitionCode::Unchanged, member: $member);
    }

    public static function created(ChannelMember $member, string $lastReadMessageId): self
    {
        return new self(
            code: ReadMarkTransitionCode::Created,
            member: $member,
            lastReadMessageId: $lastReadMessageId,
        );
    }

    public static function rejected(): self
    {
        return new self(code: ReadMarkTransitionCode::Rejected);
    }
}
