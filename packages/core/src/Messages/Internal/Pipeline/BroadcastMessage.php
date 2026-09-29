<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\ChatManager;
use Chatom\Events\EventEnvelope;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Models\Message;
use Chatom\Messages\Pipeline\SendContext;
use Chatom\Spaces\Internal\SpaceRegistry;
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
        private SpaceRegistry $spaces,
    ) {}

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);

        if ($this->context->hasMessage() && ! $data->silent) {
            $message = $this->context->message();
            $space = $this->spaces->get($data->space ?? 'default');
            $broadcastDriver = $space->driverOverride('broadcast');

            DB::connection($this->context->operation->connection)->afterCommit(
                fn () => $this->broadcast(data: $data, message: $message, driver: $broadcastDriver, spaceId: $space->getId()),
            );
        }

        return $next($data);
    }

    private function broadcast(SendMessageInput $data, Message $message, ?string $driver, string $spaceId): void
    {
        $messageId = (string) $message->getKey();
        $senderId = (string) $data->sender->getChatomId();
        $revision = (int) $message->getAttribute('revision');
        $position = $message->getAttribute('position');

        $this->manager->broadcastDriver($driver)->toChannel(
            channelId: $data->channelId,
            event: 'message.created',
            payload: EventEnvelope::wrap(
                wireKey: 'message.created',
                eventId: 'message.created:'.$messageId,
                data: [
                    'id' => $messageId,
                    'channel_id' => $data->channelId,
                    'sender_id' => $senderId,
                    'type' => $message->type->value,
                    'body' => $message->body,
                    'client_message_id' => $message->client_message_id,
                ],
                space: $spaceId,
                actorId: $senderId,
                resourceRevision: $revision,
                channelPosition: is_numeric($position) ? (int) $position : null,
            ),
        );
    }
}
