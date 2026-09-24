<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\ChatManager;
use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Models\Messages\Message;
use Chatom\Panels\PanelRegistry;
use Chatom\Pipeline\SendContext;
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
            $panel = $this->panels->get($data->panel ?? 'default');
            $broadcastDriver = $panel->driverOverride('broadcast');

            DB::connection($this->context->operation->connection)->afterCommit(
                fn () => $this->broadcast(data: $data, message: $message, driver: $broadcastDriver, panelId: $panel->getId()),
            );
        }

        return $next($data);
    }

    private function broadcast(SendMessageData $data, Message $message, ?string $driver, string $panelId): void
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
                // The client-supplied idempotency key + the sender as the actor-tag:
                // the optimistic sender reconciles its own pending message against this
                // echo by (actor_id, client_message_id) — the same reconcile model the
                // reaction/extension actor-tag uses. Additive; existing fields kept.
                'client_message_id' => $message->client_message_id,
                'actor_id' => (string) $data->sender->getChatomId(),
                'panel' => $panelId,
            ],
        );
    }
}
