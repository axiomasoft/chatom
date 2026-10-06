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

/**
 * D-REACTION-STORM: many users toggle reactions on one message. Every seeded (user, emoji) pair exists, so an even
 * iteration removes a pair and the next one puts the same pair back: both are real transitions and the dataset ends unchanged.
 */
final class ReactionStorm extends Profile
{
    private Reactions $reactions;

    private MessageId $message;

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
        $this->reactions = app(Reactions::class);
        $this->message = MessageId::from($this->layout->stormMessageId());
    }

    public function iteration(int $worker): string
    {
        $pair = $this->n >> 1;
        $user = ActorRef::of('user', $this->layout->userId(($worker * 131 + $pair) % $this->tier->stormUsers));
        $emoji = Names::EMOJIS[$pair % count(Names::EMOJIS)];

        if ($this->n++ % 2 === 0) {
            $this->reactions->remove(new RemoveReaction(message: $this->message, actor: $user, emoji: $emoji));

            return 'reaction_remove';
        }

        $this->reactions->add(new AddReaction(message: $this->message, actor: $user, emoji: $emoji));

        return 'reaction_add';
    }

    public function params(): array
    {
        return ['users' => $this->tier->stormUsers, 'emojis' => count(Names::EMOJIS), 'model' => 'closed'];
    }
}
