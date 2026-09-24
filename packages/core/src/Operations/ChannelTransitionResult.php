<?php

declare(strict_types=1);

namespace Chatom\Operations;

use Chatom\Enums\Channels\ChannelTransitionCode;
use Chatom\Models\Channels\Channel;

final readonly class ChannelTransitionResult
{
    public function __construct(
        public ChannelTransitionCode $code,
        public ?Channel $channel = null,
    ) {}

    public static function created(Channel $channel): self
    {
        return new self(ChannelTransitionCode::Created, $channel);
    }

    public static function unchanged(Channel $channel): self
    {
        return new self(ChannelTransitionCode::Unchanged, $channel);
    }

    public static function rejected(ChannelTransitionCode $code): self
    {
        return new self($code);
    }
}
