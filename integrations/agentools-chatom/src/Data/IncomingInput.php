<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Data;

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Nodes\Shape;
use Chatom\Spaces\Data\SpaceId;

/** Ref-only adapter envelope. This is a proposed translation contract, not a confirmed owner wire API. */
final readonly class IncomingInput
{
    public function __construct(public ?string $tenant, public SpaceId $origin, public SpaceId $space,
        public string $eventId, public string $family, public SourceReference $source, public int $revision,
        public IncomingTarget $target)
    {
        Shape::id($eventId);

        if (! in_array($family, ['message.created', 'message.restored'], true) || $revision < 1 || $source->owner !== 'chatom') {
            throw new BridgeFailure('INPUT_INVALID');
        }
    }

    public function key(): string
    {
        return BridgeKeys::hash(['v' => 1, 'tenant' => BridgeKeys::tenant($this->tenant), 'origin' => $this->origin->value,
            'event' => $this->eventId, 'assistant' => $this->target->assistant]);
    }

    public function hash(): string
    {
        return BridgeKeys::hash($this->toArray());
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['version' => 1, 'tenant' => $this->tenant, 'origin' => $this->origin->value, 'space' => $this->space->value,
            'event_id' => $this->eventId, 'family' => $this->family, 'source' => $this->source->toArray(),
            'revision' => $this->revision, 'assistant' => $this->target->assistant,
            'destination_revision' => $this->target->policyRevision, 'audience_policy' => 'agentools.initial-text.v1'];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        Shape::keys($data, ['version', 'tenant', 'origin', 'space', 'event_id', 'family', 'source', 'revision',
            'assistant', 'destination_revision', 'audience_policy']);

        if ($data['version'] !== 1 || (! is_string($data['tenant']) && $data['tenant'] !== null)
            || ! is_int($data['revision']) || $data['audience_policy'] !== 'agentools.initial-text.v1') {
            throw new BridgeFailure('INPUT_INVALID');
        }

        return new self($data['tenant'], SpaceId::from(Shape::id($data['origin'])), SpaceId::from(Shape::id($data['space'])),
            Shape::id($data['event_id']), Shape::id($data['family']), SourceReference::fromArray(Shape::record($data['source'])),
            $data['revision'], new IncomingTarget(Shape::id($data['assistant']), Shape::id($data['destination_revision'])));
    }
}
