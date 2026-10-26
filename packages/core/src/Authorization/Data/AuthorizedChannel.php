<?php

declare(strict_types=1);

namespace Chatom\Authorization\Data;

use Chatom\Attributes\Api;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Members\Data\MemberView;
use LogicException;

/** Server-issued identity; authority is retained only in the active operation registry. */
#[Api(since: '1.0')]
final readonly class AuthorizedChannel
{
    private function __construct(public ChannelSnapshot $snapshot, public MemberView $member, public ?GrantableAction $action, public ChannelAccessIntent $intent) {}

    private function __clone() {}

    public function __serialize(): array
    {
        throw new LogicException('Operation handles cannot be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Operation handles cannot be unserialized.');
    }
}
