<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Data;

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use AgenTools\Chatom\Nodes\Shape;
use Chatom\Spaces\Data\SpaceId;

/** Proposed owner translation contract. No source text or derived content is transferred. */
final readonly class SourceInvalidation
{
    public function __construct(public ?string $tenant, public SpaceId $origin, public SpaceId $space,
        public SourceReference $source, public string $eventId, public int $watermark, public string $cause,
        public string $dependency)
    {
        Shape::id($eventId);

        if ($source->owner !== 'chatom' || $watermark < 1 || ! in_array($dependency, SourceLifecycle::DEPENDENCIES, true)
            || ! in_array($cause, ['message.updated', 'message.hidden', 'message.deleted', 'purge'], true)) {
            throw new BridgeFailure('INVALIDATION_INVALID');
        }
    }

    public function key(): string
    {
        return BridgeKeys::hash(['v' => 1, 'tenant' => BridgeKeys::tenant($this->tenant), 'origin' => $this->origin->value,
            'event' => $this->eventId, 'dependency' => $this->dependency]);
    }

    /** Native cleanup work is attached to a content-free fact, not the source's retained text snapshot. */
    public function dispatchEventId(): string
    {
        return $this->cause === 'purge' ? $this->eventId : BridgeKeys::hash([
            'v' => 1, 'kind' => 'source-invalidation', 'tenant' => BridgeKeys::tenant($this->tenant), 'origin' => $this->origin->value, 'event' => $this->eventId]);
    }

    public function hash(): string
    {
        return BridgeKeys::hash($this->toArray());
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['version' => 1, 'tenant' => $this->tenant, 'origin' => $this->origin->value, 'space' => $this->space->value,
            'source' => $this->source->toArray(), 'event_id' => $this->eventId, 'watermark' => $this->watermark,
            'cause' => $this->cause, 'dependency' => $this->dependency, 'destination_revision' => 'source-cancel.v1',
            'audience_policy' => 'agentools.invalidation.refs.v1'];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        Shape::keys($data, ['version', 'tenant', 'origin', 'space', 'source', 'event_id', 'watermark', 'cause', 'dependency', 'destination_revision', 'audience_policy']);

        if ($data['version'] !== 1 || (! is_string($data['tenant']) && $data['tenant'] !== null) || ! is_int($data['watermark'])
            || $data['destination_revision'] !== 'source-cancel.v1' || $data['audience_policy'] !== 'agentools.invalidation.refs.v1') {
            throw new BridgeFailure('INVALIDATION_INVALID');
        }

        return new self($data['tenant'], SpaceId::from(Shape::id($data['origin'])), SpaceId::from(Shape::id($data['space'])),
            SourceReference::fromArray(Shape::record($data['source'])), Shape::id($data['event_id']), $data['watermark'],
            Shape::id($data['cause']), Shape::id($data['dependency']));
    }
}
