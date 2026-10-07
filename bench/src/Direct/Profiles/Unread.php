<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct\Profiles;

use Chatom\Actors\Data\ActorRef;
use Chatom\Bench\Dataset\Names;
use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\Stage;
use Chatom\Bench\Direct\Timing;
use Chatom\Channels\Data\ChannelId;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Data\TotalUnread;
use Chatom\ReadState\Data\UnreadCount;
use LogicException;

/** D-UNREAD: the unread queries of readers with growing backlog (R0…RALL); growth of the p95 with the backlog is H3. */
final class Unread extends Profile
{
    private ?ReadState $readState = null;

    private ?ActorRef $reader = null;

    private ?ChannelId $channel = null;

    private int $n = 0;

    public function id(): string
    {
        return 'D-UNREAD';
    }

    public function primaryOp(): string
    {
        return 'total_unread:RALL';
    }

    public function opName(): string
    {
        return 'total_unread';
    }

    public function stages(): array
    {
        [$warmup, $duration] = Timing::for($this->tier);
        $window = $this->tier->name === 'ref' ? 60.0 : $duration;

        return array_map(static fn (string $reader): Stage => new Stage($reader, 4, min($warmup, 10.0), $window), Names::READERS);
    }

    public function boot(int $worker, Stage $stage): void
    {
        $index = array_search($stage->suffix, Names::READERS, true);
        $this->readState = resolve(ReadState::class);
        $this->reader = ActorRef::of('user', $this->layout->readerId((int) $index));
        $this->channel = ChannelId::from($this->layout->channelId(Names::HOT_CHANNEL));
    }

    public function iteration(int $worker): string
    {
        if ($this->n++ % 2 === 0) {
            ($this->readState ?? throw new LogicException('Bench profile must be prepared and booted before use.'))->totalUnread(new TotalUnread(actor: $this->reader ?? throw new LogicException('Bench profile must be prepared and booted before use.')));

            return 'total_unread';
        }
        ($this->readState ?? throw new LogicException('Bench profile must be prepared and booted before use.'))->unreadCount(new UnreadCount(channel: $this->channel ?? throw new LogicException('Bench profile must be prepared and booted before use.'), actor: $this->reader ?? throw new LogicException('Bench profile must be prepared and booted before use.')));

        return 'unread';
    }

    public function params(): array
    {
        return ['readers' => Names::READERS, 'backlogs' => $this->tier->readerBacklogs, 'model' => 'closed'];
    }
}
