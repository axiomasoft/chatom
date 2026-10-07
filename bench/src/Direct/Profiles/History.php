<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct\Profiles;

use Chatom\Bench\Dataset\Names;
use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\Stage;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\MessageHistory;
use Illuminate\Pagination\Cursor;
use LogicException;

/** D-HISTORY: first page and a page from the middle of the hot channel; a keyset cursor makes their cost equal. */
final class History extends Profile
{
    private ?Messages $messages = null;

    private ?ChannelId $channel = null;

    private string $deep = '';

    private int $n = 0;

    public function id(): string
    {
        return 'D-HISTORY';
    }

    public function primaryOp(): string
    {
        return 'history_deep';
    }

    public function opName(): string
    {
        return 'history_first';
    }

    public function boot(int $worker, Stage $stage): void
    {
        $this->messages = resolve(Messages::class);
        $this->channel = ChannelId::from($this->layout->channelId(Names::HOT_CHANNEL));
        $middle = intdiv($this->tier->hotMessages, 2);
        $cursor = new Cursor(['position' => $middle, 'id' => $this->layout->messageId(Names::HOT_CHANNEL, $middle)], true);
        $this->deep = $cursor->encode();
    }

    public function iteration(int $worker): string
    {
        $deep = $this->n++ % 2 === 1;
        ($this->messages ?? throw new LogicException('Bench profile must be prepared and booted before use.'))->history(new MessageHistory(channel: $this->channel ?? throw new LogicException('Bench profile must be prepared and booted before use.'), cursor: $deep ? $this->deep : null, limit: 50));

        return $deep ? 'history_deep' : 'history_first';
    }

    public function params(): array
    {
        return ['page' => 50, 'deep_position' => intdiv($this->tier->hotMessages, 2), 'model' => 'closed'];
    }
}
