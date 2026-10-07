<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\ChatManager;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Notifications\Data\PushNotificationData;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;

final readonly class NotifyOfflineMembers implements Stage
{
    public function __construct(
        private ChatManager $manager,
        private PresenceStore $presence,
        private ChannelRepository $channels,
        private SpaceRegistry $spaces,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        if ($data->silent) {
            return;
        }

        $recipients = $this->offlineRecipients(data: $data);

        if ($recipients !== []) {
            $notification = $this->notification(data: $data, context: $context);
            $pushDriver = $this->spaces->get($data->space ?? 'default')->driverOverride('push');

            $this->manager->pushDriver($pushDriver)->sendBulk(
                userIds: $recipients,
                notification: $notification,
            );
        }

    }

    /**
     * Active, notifiable members of the channel who are not the sender and not
     * currently online.
     *
     * @return array<int, string|int>
     */
    private function offlineRecipients(SendMessageInput $data): array
    {
        return $this->channels->notifiableMemberIds(
            channelId: $data->channelId,
            exceptUserId: resolve(ActorDirectory::class)->refOf($data->sender),
            space: $data->space,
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

    private function notification(SendMessageInput $data, OperationContext $context): PushNotificationData
    {
        $message = $context->get(SentMessage::class)->message;

        return new PushNotificationData(
            title: $data->sender->getChatomName(),
            body: (string) $message->body,
            data: [
                'channel_id' => $data->channelId,
                'message_id' => Values::string($message->getKey()),
            ],
        );
    }
}
