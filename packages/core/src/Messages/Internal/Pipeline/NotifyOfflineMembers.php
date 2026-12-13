<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\ChatManager;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Pipeline\CompletedMessage;
use Chatom\Notifications\Data\PushNotificationData;
use Chatom\Notifications\Enums\PushDeliveryMode;
use Chatom\Notifications\Internal\Drivers\NullPushDriver;
use Chatom\Notifications\Internal\PushDispatchPolicy;
use Chatom\Notifications\Internal\WakePushRelay;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Realtime\Internal\Contracts\HighScalePresenceStore;
use Chatom\Spaces\Internal\ScopeResolver;
use Packman\Attributes\Internal;

#[Internal]
final readonly class NotifyOfflineMembers implements Stage
{
    public function __construct(
        private ChatManager $manager,
        private PresenceStore $presence,
        private ChannelRepository $channels,
        private ScopeResolver $scopes,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        // A silent message and one the stream withholds (pending) notify nobody.
        if ($data->silent || $context->get(CompletedMessage::class)->message->status->isHiddenFromStream()) {
            return;
        }

        $policy = $context->get(PushDispatchPolicy::class);

        if (! $policy->enabled) {
            return;
        }

        if ($policy->mode === PushDeliveryMode::Durable) {
            dispatch(new WakePushRelay($context->space()->value));

            return;
        }
        $driver = $this->manager->pushDriver($policy->driverKey);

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
        $members = $this->channels->notifiableMembers(
            channelId: $data->channelId,
            except: resolve(ActorDirectory::class)->refOf($data->sender),
            space: $data->space,
        )->all();

        if ($members === []) {
            return [];
        }

        if (! $this->presence instanceof HighScalePresenceStore) {
            return array_values(array_filter($members, fn (ActorRef $member): bool => ! $this->isOnline($member)));
        }

        $offline = [];

        foreach (array_chunk($members, 500) as $chunk) {
            $keys = [];
            foreach ($chunk as $member) {
                $keys[] = $this->scopes->actorKey('online', $member);
            }
            $online = $this->presence->existsMany($keys);
            foreach ($chunk as $index => $member) {
                if (! ($online[$keys[$index]] ?? false)) {
                    $offline[] = $member;
                }
            }
        }

        return $offline;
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
        $message = $context->get(CompletedMessage::class)->message;

        return new PushNotificationData(
            title: $data->sender->getChatomName(),
            body: $message->body,
            data: [
                'channel_id' => $data->channelId,
                'message_id' => $message->id->value,
            ],
        );
    }
}
