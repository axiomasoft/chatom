<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct\Profiles;

use Chatom\Actors\Data\ActorRef;
use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\Stage;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use LogicException;

/** D-SEND-MANY: send into a random channel (hot and roster excluded), as a member of that channel; the baseline. */
final class SendMany extends Profile
{
    private ?Messages $messages = null;

    private string $nonce = '';

    private int $n = 0;

    public function id(): string
    {
        return 'D-SEND-MANY';
    }

    public function primaryOp(): string
    {
        return 'send';
    }

    public function opName(): string
    {
        return 'send';
    }

    public function boot(int $worker, Stage $stage): void
    {
        $this->messages = resolve(Messages::class);
        $this->nonce = dechex(getmypid() === false ? 0 : getmypid()).'-'.dechex(time()).'-'.$worker;
    }

    public function iteration(int $worker): string
    {
        $channel = mt_rand(2, $this->tier->channels - 1);
        $sender = $this->layout->userId($this->layout->memberOf($channel));
        ($this->messages ?? throw new LogicException('Bench profile must be prepared and booted before use.'))->send(SendMessage::text(ChannelId::from($this->layout->channelId($channel)), ActorRef::of('user', $sender), 'bench '.$this->n)->withClientMessageId($this->nonce.'-'.$this->n++));

        return 'send';
    }

    public function params(): array
    {
        return ['channels' => $this->tier->channels - 2, 'model' => 'closed'];
    }
}
