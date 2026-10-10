<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct\Profiles;

use Chatom\Actors\Data\ActorRef;
use Chatom\Bench\Dataset\Names;
use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\Stage;
use Chatom\Channels\Data\ChannelId;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\AddMember;
use Chatom\Members\Data\RemoveMember;
use LogicException;

/** D-JOIN-STORM: users from outside the roster join and leave the roster channel; each transition moves member_count by one seat under the channel lock. */
final class JoinStorm extends Profile
{
    private ?Members $members = null;

    private ?ChannelId $channel = null;

    private ?ActorRef $owner = null;

    private int $n = 0;

    public function id(): string
    {
        return 'D-JOIN-STORM';
    }

    public function primaryOp(): string
    {
        return 'member_add';
    }

    public function opName(): string
    {
        return 'member_add';
    }

    public function boot(int $worker, Stage $stage): void
    {
        $this->members = resolve(Members::class);
        $this->channel = ChannelId::from($this->layout->channelId(Names::ROSTER_CHANNEL));
        $this->owner = ActorRef::of('user', $this->layout->actorId());
    }

    public function iteration(int $worker): string
    {
        // Pool users sit past the roster (indexes >= rosterMembers); every worker owns a slice of 10 000 of them.
        $user = ActorRef::of('user', $this->layout->userId($this->tier->rosterMembers + $worker * 10000 + ($this->n >> 1) % 10000));

        if ($this->n++ % 2 === 0) {
            ($this->members ?? throw new LogicException('Bench profile must be prepared and booted before use.'))->add(new AddMember(channel: $this->channel ?? throw new LogicException('Bench profile must be prepared and booted before use.'), member: $user, actor: $this->owner ?? throw new LogicException('Bench profile must be prepared and booted before use.')));

            return 'member_add';
        }
        ($this->members ?? throw new LogicException('Bench profile must be prepared and booted before use.'))->remove(new RemoveMember(channel: $this->channel ?? throw new LogicException('Bench profile must be prepared and booted before use.'), member: $user, actor: $this->owner ?? throw new LogicException('Bench profile must be prepared and booted before use.')));

        return 'member_remove';
    }

    public function params(): array
    {
        return ['roster' => $this->tier->rosterMembers, 'model' => 'closed'];
    }
}
