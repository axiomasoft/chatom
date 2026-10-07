<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct\Profiles;

use Chatom\Actors\Data\ActorRef;
use Chatom\Bench\Dataset\Names;
use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\Stage;
use Chatom\Messages\Data\MessageId;
use Chatom\Reactions\Contracts\Reactions;
use Chatom\Reactions\Data\AddReaction;
use Chatom\Reactions\Data\RemoveReaction;
use LogicException;

/**
 * D-REACTION-STORM: many users toggle reactions on one message. Every seeded (user, emoji) pair exists, so an even
 * iteration removes a pair and the next one puts the same pair back: both are real transitions and the dataset ends unchanged.
 */
final class ReactionStorm extends Profile
{
    private ?Reactions $reactions = null;

    private ?MessageId $message = null;

    private int $n = 0;

    public function id(): string
    {
        return 'D-REACTION-STORM';
    }

    public function primaryOp(): string
    {
        return 'reaction_remove';
    }

    public function opName(): string
    {
        return 'reaction_remove';
    }

    protected function workers(): int
    {
        return 32;
    }

    public function boot(int $worker, Stage $stage): void
    {
        $this->reactions = resolve(Reactions::class);
        $this->message = MessageId::from($this->layout->stormMessageId());
    }

    public function iteration(int $worker): string
    {
        $pair = $this->n >> 1;
        $user = ActorRef::of('user', $this->layout->userId(($worker * 131 + $pair) % $this->tier->stormUsers));
        $emoji = Names::EMOJIS[$pair % count(Names::EMOJIS)];

        if ($this->n++ % 2 === 0) {
            ($this->reactions ?? throw new LogicException('Bench profile must be prepared and booted before use.'))->remove(new RemoveReaction(message: $this->message ?? throw new LogicException('Bench profile must be prepared and booted before use.'), actor: $user, emoji: $emoji));

            return 'reaction_remove';
        }
        ($this->reactions ?? throw new LogicException('Bench profile must be prepared and booted before use.'))->add(new AddReaction(message: $this->message ?? throw new LogicException('Bench profile must be prepared and booted before use.'), actor: $user, emoji: $emoji));

        return 'reaction_add';
    }

    public function params(): array
    {
        return ['users' => $this->tier->stormUsers, 'emojis' => count(Names::EMOJIS), 'model' => 'closed'];
    }
}
