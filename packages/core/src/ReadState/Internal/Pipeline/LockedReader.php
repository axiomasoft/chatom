<?php

declare(strict_types=1);

namespace Chatom\ReadState\Internal\Pipeline;

use Chatom\Members\Models\ChannelMember;

final readonly class LockedReader
{
    public function __construct(public ?ChannelMember $member) {}
}
