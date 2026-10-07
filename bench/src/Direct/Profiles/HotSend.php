<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct\Profiles;

use Chatom\Actors\Data\ActorRef;
use Chatom\Bench\Dataset\Names;
use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\Stage;
use Chatom\Bench\Direct\Timing;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use LogicException;

/** D-HOT-SEND: every worker sends into the hot channel; stages of 8, 32 and 64 workers find the throughput ceiling (H1). */
final class HotSend extends Profile
{
    private const array LEVELS = [8, 32, 64];

    private ?Messages $messages = null;

    private string $nonce = '';

    private int $n = 0;

    private string $channel = '';

    public function id(): string
    {
        return 'D-HOT-SEND';
    }

    public function primaryOp(): string
    {
        return 'send:w32';
    }

    public function opName(): string
    {
        return 'send';
    }

    public function stages(): array
    {
        [$warmup, $duration] = Timing::for($this->tier);

        return array_map(static fn (int $workers): Stage => new Stage('w'.$workers, $workers, $warmup, $duration), self::LEVELS);
    }

    public function boot(int $worker, Stage $stage): void
    {
        $this->messages = resolve(Messages::class);
        $this->channel = $this->layout->channelId(Names::HOT_CHANNEL);
        $this->nonce = dechex(getmypid() === false ? 0 : getmypid()).'-'.dechex(time()).'-'.$stage->suffix.'-'.$worker;
    }

    public function iteration(int $worker): string
    {
        $sender = $this->layout->userId(($worker * 7919 + $this->n) % $this->tier->hotMembers());
        ($this->messages ?? throw new LogicException('Bench profile must be prepared and booted before use.'))->send(SendMessage::text(ChannelId::from($this->channel), ActorRef::of('user', $sender), 'bench hot '.$this->n)->withClientMessageId($this->nonce.'-'.$this->n++));

        return 'send';
    }

    public function params(): array
    {
        return ['levels' => self::LEVELS, 'model' => 'closed'];
    }
}
