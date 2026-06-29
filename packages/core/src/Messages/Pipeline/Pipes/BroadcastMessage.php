<?php

declare(strict_types=1);

namespace Chatom\Messages\Pipeline\Pipes;

use Chatom\ChatManager;
use Chatom\Messages\Message;
use Chatom\Messages\MessagePipe;
use Chatom\Messages\Pipeline\SendContext;
use Chatom\Messages\SendMessageData;
use Chatom\Panels\PanelRegistry;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Pipe 8 — side-effect, AFTER the boundary. Fans the stored message out over the
 * realtime transport via the configured BroadcastDriver. With the Null driver
 * this is silent (tests/CI). Runs only once a message exists; a silent message
 * is not broadcast.
 *
 * The transport call is deferred to DB::afterCommit (F10): the pipeline runs in a
 * transaction, so we must broadcast only once the message+outbox have committed,
 * and never while the transaction is open. Outside a transaction afterCommit runs
 * the callback immediately.
 */
final readonly class BroadcastMessage implements MessagePipe
{
    public function __construct(
        private ChatManager $manager,
        private SendContext $context,
        private PanelRegistry $panels,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if ($this->context->hasMessage() && ! $data->silent) {
            $message = $this->context->message();
            $broadcastDriver = $this->panels->get($data->panel ?? 'default')->driverOverride('broadcast');

            DB::afterCommit(fn () => $this->broadcast(data: $data, message: $message, driver: $broadcastDriver));
        }

        return $next($data);
    }

    private function broadcast(SendMessageData $data, Message $message, ?string $driver): void
    {
        $this->manager->broadcastDriver($driver)->toChannel(
            channelId: $data->channelId,
            event: 'message.created',
            payload: [
                'id' => (string) $message->getKey(),
                'channel_id' => $data->channelId,
                'sender_id' => (string) $data->sender->getChatomId(),
                'type' => $message->type->value,
                'body' => $message->body,
            ],
        );
    }
}
