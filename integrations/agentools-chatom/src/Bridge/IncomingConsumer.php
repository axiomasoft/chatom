<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageType;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Spaces\Space;

final readonly class IncomingConsumer implements OutboxConsumer
{
    public const string KEY = 'agentools.chatom.input';

    public function __construct(private IncomingSelection $selection, private MessageSnapshotReader $messages,
        private DeliveryWriter $deliveries, private BridgeScope $scope, private SourceLifecycle $lifecycle) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        if (! in_array($record->event, ['message.created', 'message.restored', 'message.updated', 'message.hidden', 'message.deleted'], true)) {
            return false;
        }
        $id = $record->payload['id'] ?? null;
        $channel = $record->payload['channel_id'] ?? null;
        $revision = $record->payload['__resource_revision'] ?? null;

        if (! is_string($id) || ! is_string($channel) || ! is_int($revision)) {
            return false;
        }
        $source = SourceReference::fromArray(['owner' => 'chatom', 'id' => $id, 'channel_id' => $channel]);

        if (in_array($record->event, ['message.updated', 'message.hidden', 'message.deleted'], true)) {
            // Explicit cancellation policy: source edits/redaction never reopen the original Turn or auto-generate.
            $this->lifecycle->invalidate($space->spaceId(), $source, $revision, $record->eventId, $record->event);

            return true;
        }
        $message = $this->messages->find($space->spaceId(), MessageId::from($id));

        if (! $message instanceof MessageSnapshot || $message->channel->value !== $channel || $message->revision !== $revision
            || $message->status->isHiddenFromStream() || $message->type !== MessageType::Regular
            || $message->sender->type === AssistantProvider::TYPE) {
            return false;
        }
        $targets = $this->selection->targets($space->spaceId(), $message);

        if ($targets === [] || ! $this->lifecycle->admit($space->spaceId(), $source, $revision)) {
            return false;
        }
        $worked = false;
        foreach ($targets as $target) {
            $input = new IncomingInput($this->scope->tenant(), $space->spaceId(), $this->scope->canonical($space->spaceId()),
                $record->eventId, $record->event, SourceReference::fromArray(['owner' => 'chatom', 'id' => $id, 'channel_id' => $channel]),
                $revision, $target);
            $this->deliveries->stage($space->spaceId(), DeliverySource::event($record->eventId), self::KEY, $input->key(), $input->toArray());
            $worked = true;
        }

        return $worked;
    }
}
