<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct\Profiles;

use Chatom\Actors\Data\ActorRef;
use Chatom\Bench\Dataset\Names;
use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\Stage;
use Chatom\Documents\Contracts\Documents;
use Chatom\Documents\Data\ActOnNode;
use Chatom\Messages\Data\MessageId;
use LogicException;

/** D-POLL-VOTE: voters of the seeded poll switch to another option, which deletes and inserts a ballot and rewrites the tally. */
final class PollVote extends Profile
{
    private ?Documents $documents = null;

    private ?MessageId $message = null;

    private int $n = 0;

    public function id(): string
    {
        return 'D-POLL-VOTE';
    }

    public function primaryOp(): string
    {
        return 'vote';
    }

    public function opName(): string
    {
        return 'vote';
    }

    protected function workers(): int
    {
        return 32;
    }

    public function boot(int $worker, Stage $stage): void
    {
        $this->documents = resolve(Documents::class);
        $this->message = MessageId::from($this->layout->pollMessageId());
    }

    public function iteration(int $worker): string
    {
        $voter = ($worker * 997 + $this->n) % $this->tier->pollVotes;
        $options = $this->tier->pollOptions;
        // Seeded voter `v` holds option `v mod options`; the cycle below always picks a different one.
        $option = ($voter + 1 + $this->n % ($options - 1)) % $options;
        $this->n++;
        ($this->documents ?? throw new LogicException('Bench profile must be prepared and booted before use.'))->act(new ActOnNode(message: $this->message ?? throw new LogicException('Bench profile must be prepared and booted before use.'), instanceId: Names::POLL_INSTANCE, actionId: 'vote', value: 'o'.$option, actor: ActorRef::of('user', $this->layout->userId($voter))));

        return 'vote';
    }

    public function params(): array
    {
        return ['voters' => $this->tier->pollVotes, 'options' => $this->tier->pollOptions, 'model' => 'closed'];
    }
}
