<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Spaces\Data\SpaceId;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface MessageReadLocks
{
    /** @param list<LockedChannel> $lockedChannels No SQL or additional channel locks. */
    public function fromOperation(OperationContext $context, array $lockedChannels): MessageReadLockScope;

    /**
     * Requires an existing space transaction; locks at most 500 channels in canonical order.
     *
     * @param  list<ChannelId>  $channels
     */
    public function forTransaction(SpaceId $space, array $channels): MessageReadLockScope;

    /**
     * No SQL, no new locks and no extension of coverage.
     *
     * @param  list<ChannelId>  $channels
     */
    public function assertValid(MessageReadLockScope $scope, SpaceId $space, array $channels): void;

    /**
     * Snapshots at scope acquisition, in canonical channel order; no SQL.
     *
     * @return list<ChannelSnapshot>
     */
    public function channelSnapshots(MessageReadLockScope $scope): array;
}
