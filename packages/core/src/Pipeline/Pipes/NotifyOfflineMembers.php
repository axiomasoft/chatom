<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\ChatManager;
use Chatom\Contracts\Channels\ChannelRepository;
use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Contracts\Presence\PresenceStore;
use Chatom\Data\Messages\PushNotificationData;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Panels\PanelRegistry;
use Chatom\Pipeline\SendContext;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Pipe 10 — side-effect, AFTER the boundary. Pushes the new message to members
 * who are offline and have notifications on, via the configured PushDriver
 * (Null = silent). Offline-ness comes from the PresenceStore (its own miss =
 * treat as offline). The sender and muted/notifications-off members are skipped.
 * A silent message notifies no one.
 *
 * The push fan-out is deferred to DB::afterCommit (F10): the pipeline runs in a
 * transaction, so members are notified only once the message has committed, and
 * no push transport runs while the transaction is open. Outside a transaction
 * afterCommit runs the callback immediately.
 */
final readonly class NotifyOfflineMembers implements MessagePipe
{
    public function __construct(
        private ChatManager $manager,
        private PresenceStore $presence,
        private ChannelRepository $channels,
        private SendContext $context,
        private PanelRegistry $panels,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if (! $this->context->hasMessage() || $data->silent) {
            return $next($data);
        }

        $recipients = $this->offlineRecipients(data: $data);

        if ($recipients !== []) {
            $notification = $this->notification(data: $data);
            $pushDriver = $this->panels->get($data->panel ?? 'default')->driverOverride('push');

            DB::connection($this->context->operation->connection)->afterCommit(fn () => $this->manager->pushDriver($pushDriver)->sendBulk(
                userIds: $recipients,
                notification: $notification,
            ));
        }

        return $next($data);
    }

    /**
     * Active, notifiable members of the channel who are not the sender and not
     * currently online.
     *
     * @return array<int, string|int>
     */
    private function offlineRecipients(SendMessageData $data): array
    {
        return $this->channels->notifiableMemberIds(
            channelId: $data->channelId,
            exceptUserId: $data->sender->getChatomId(),
            panel: $data->panel,
        )
            ->reject(fn (string|int $userId): bool => $this->isOnline((string) $userId))
            ->values()
            ->all();
    }

    /**
     * Whether a presence heartbeat for the actor is still live. The presence key
     * convention is owned by the PresenceService (Unit 9b); here we read the same
     * "online:{id}" heartbeat key — a store miss means offline.
     */
    private function isOnline(string $userId): bool
    {
        return $this->presence->exists("online:{$userId}");
    }

    private function notification(SendMessageData $data): PushNotificationData
    {
        $message = $this->context->message();

        return new PushNotificationData(
            title: $data->sender->getChatomName(),
            body: (string) $message->body,
            data: [
                'channel_id' => $data->channelId,
                'message_id' => (string) $message->getKey(),
            ],
        );
    }
}
