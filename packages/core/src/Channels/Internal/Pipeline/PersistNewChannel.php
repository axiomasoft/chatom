<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Pipeline;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Members\Enums\MemberRole;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final readonly class PersistNewChannel implements Stage
{
    public function __construct(private ChannelRepository $channels, private ChannelCreation $creation) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof CreateChannelInput);
        $space = $context->space()->value;
        $channel = $this->channels->create(attributes: ['type' => $input->type, 'name' => $input->name, 'title' => $input->title, 'created_by_type' => $input->createdBy->type, 'created_by_id' => $input->createdBy->id, 'settings' => $input->settings === [] ? null : $input->settings, 'extra_data' => $input->extraData === [] ? null : $input->extraData], space: $space);
        $seated = [$this->creation->seat(channel: $channel, userId: $input->createdBy, role: MemberRole::Owner, space: $space)];
        $ids = collect($input->memberIds)->reject(fn (ActorRef $id): bool => (string) $id === (string) $input->createdBy)->unique(fn (ActorRef $id): string => (string) $id)->values();
        foreach ($ids as $id) {
            $seated[] = $this->creation->seat(channel: $channel, userId: $id, role: MemberRole::Member, space: $space);
        }
        $context->put(new TransitionOutcome($channel));
        $this->creation->record(context: $context, channel: $channel, seated: $seated, outbox: true);
    }
}
