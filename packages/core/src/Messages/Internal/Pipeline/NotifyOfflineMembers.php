<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\ChatManager;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\MessageVisibility;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Notifications\Data\PushNotificationData;
use Chatom\Notifications\Internal\Drivers\NullPushDriver;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;

final readonly class NotifyOfflineMembers implements Stage
{
    public function __construct(
        private ChatManager $manager,
        private PresenceStore $presence,
        private ChannelRepository $channels,
        private SpaceRegistry $spaces,
        private ScopeResolver $scopes,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        // A silent message and one the stream withholds (pending) notify nobody.
        if ($data->silent || ! MessageVisibility::stream()->shows($context->get(SentMessage::class)->message)) {
            return;
        }

        $driver = $this->manager->pushDriver($this->spaces->get($data->space ?? 'default')->driverOverride('push'));

        // The default transport drops everything: reading the roster and probing presence per member for it would cost
        // a query plus one presence lookup per member on every send.
        if ($driver instanceof NullPushDriver) {
            return;
        }

        $recipients = $this->offlineRecipients(data: $data);

        if ($recipients !== []) {
            $driver->sendBulk($recipients, $this->notification(data: $data, context: $context));
        }
    }

    /**
     * Active, notifiable members of the channel who are not the sender and not
     * currently online.
     *
     * @return list<ActorRef>
     */
    private function offlineRecipients(SendMessageInput $data): array
    {
        return array_values($this->channels->notifiableMembers(
            channelId: $data->channelId,
            except: resolve(ActorDirectory::class)->refOf($data->sender),
            space: $data->space,
        )
            ->reject(fn (ActorRef $member): bool => $this->isOnline($member))
            ->all());
    }

    /**
     * Whether a presence heartbeat for the actor is still live: the same
     * ScopeResolver::actorKey('online', …) key PresenceService writes — a store
     * miss means offline.
     */
    private function isOnline(ActorRef $member): bool
    {
        return $this->presence->exists($this->scopes->actorKey('online', $member));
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
