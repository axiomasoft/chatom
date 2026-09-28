<?php

declare(strict_types=1);

namespace Chatom\ReadState\Internal\Data;

use Chatom\Members\Models\ChannelMember;
use Chatom\ReadState\Internal\Enums\ReadMarkTransitionCode;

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
