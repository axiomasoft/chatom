<?php

declare(strict_types=1);

namespace Chatom\Core\Tests\Support;

use Chatom\Messages\Data\SendMessageData;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Representative async entry that must use MessageService, not raw create.
 */
final class SendMessageJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public SendMessageData $data,
    ) {}

    public function handle(MessageService $messages): Message
    {
        return $messages->send($this->data);
    }
}
