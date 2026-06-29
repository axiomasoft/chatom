<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\ChatManager;
use Chatom\Contracts\ChannelRepository;
use Chatom\Contracts\MessagePipe;
use Chatom\Contracts\PresenceStore;
use Chatom\Data\PushNotificationData;
use Chatom\Data\SendMessageData;
use Chatom\Pipeline\SendContext;
use Closure;

/**
 * Pipe 10 — side-effect, AFTER the boundary. Pushes the new message to members
 * who are offline and have notifications on, via the configured PushDriver
 * (Null = silent). Offline-ness comes from the PresenceStore (its own miss =
 * treat as offline). The sender and muted/notifications-off members are skipped.
 * A silent message notifies no one.
 */
final readonly class NotifyOfflineMembers implements MessagePipe
{
    public function __construct(
        private ChatManager $manager,
        private PresenceStore $presence,
        private ChannelRepository $channels,
        private SendContext $context,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if (! $this->context->hasMessage() || $data->silent) {
            return $next($data);
        }

        $recipients = $this->offlineRecipients(data: $data);

        if ($recipients !== []) {
            $this->manager->pushDriver()->sendBulk(
                userIds: $recipients,
                notification: $this->notification(data: $data),
            );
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
