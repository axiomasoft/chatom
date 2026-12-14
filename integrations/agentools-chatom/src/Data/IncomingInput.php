<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Data;

use AgenTools\Chatom\Bridge\AgentRouteGuard;
use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Nodes\Shape;
use Chatom\Spaces\Data\SpaceId;

/** Ref-only adapter envelope. Turn identity is anchored strictly to chatom_message_uuid (trigger_key). */
final readonly class IncomingInput
{
    public const int VERSION_LEGACY = 1;

    public const int VERSION_CURRENT = 2;

    public string $triggerKey;

    public function __construct(public ?string $tenant, public SpaceId $origin, public SpaceId $space,
        public string $eventId, public string $family, public SourceReference $source, public int $revision,
        public IncomingTarget $target, ?string $triggerKey = null, public int $version = self::VERSION_CURRENT)
    {
        Shape::id($eventId);

        if (! in_array($version, [self::VERSION_LEGACY, self::VERSION_CURRENT], true)
            || ! in_array($family, ['message.created', 'message.restored'], true)
            || $revision < 1
            || $source->owner !== 'chatom') {
            throw new BridgeFailure('INPUT_INVALID');
        }

        $canonicalTriggerKey = AgentRouteGuard::triggerKeyFromMessageUuid($source->id);

        if ($triggerKey !== null && $triggerKey !== $canonicalTriggerKey) {
            throw new BridgeFailure('INPUT_INVALID');
        }

        $this->triggerKey = $canonicalTriggerKey;
    }

    public function triggerKey(): string
    {
        return $this->triggerKey;
    }

    /**
     * Canonical turn admission key, anchored strictly to chatom_message_uuid across both v1 and v2 envelopes.
     */
    public function key(): string
    {
        return BridgeKeys::hash([
            'v' => 1,
            'tenant' => BridgeKeys::tenant($this->tenant),
            'origin' => $this->origin->value,
            'channel' => $this->source->channelId(),
            'trigger_key' => $this->triggerKey,
            'assistant' => $this->target->assistant,
        ]);
    }

    /**
     * Legacy v1 transport destination_key retained strictly for verifying pre-deploy queued deliveries
     * and looking up previously committed base-format owner receipts during rolling deployment.
     */
    public function legacyTransportKey(): string
    {
        return BridgeKeys::hash([
            'v' => 1,
            'tenant' => BridgeKeys::tenant($this->tenant),
            'origin' => $this->origin->value,
            'event' => $this->eventId,
            'assistant' => $this->target->assistant,
        ]);
    }

    /**
     * Legacy v1 owner admission key (base-format event-derived key) for pre-deploy receipt lookup.
     */
    public function legacyKey(): string
    {
        return $this->legacyTransportKey();
    }

    /**
     * Legacy v1 payload hash (base-format 11-key envelope hash) for pre-deploy receipt lookup.
     */
    public function legacyHash(): string
    {
        return BridgeKeys::hash([
            'version' => self::VERSION_LEGACY,
            'tenant' => $this->tenant,
            'origin' => $this->origin->value,
            'space' => $this->space->value,
            'event_id' => $this->eventId,
            'family' => $this->family,
            'source' => $this->source->toArray(),
            'revision' => $this->revision,
            'assistant' => $this->target->assistant,
            'destination_revision' => $this->target->policyRevision,
            'audience_policy' => 'agentools.initial-text.v1',
        ]);
    }

    /**
     * Outbox delivery destination_key matching the envelope version (legacy event key for v1, message UUID for v2).
     */
    public function transportKey(): string
    {
        return $this->version === self::VERSION_LEGACY ? $this->legacyTransportKey() : $this->key();
    }

    /**
     * Canonical admission payload hash normalized across v1 outbox, v2 outbox, and capture paths.
     */
    public function hash(): string
    {
        return BridgeKeys::hash([
            'version' => self::VERSION_CURRENT,
            'tenant' => $this->tenant,
            'origin' => $this->origin->value,
            'space' => $this->space->value,
            'trigger_key' => $this->triggerKey,
            'family' => $this->family,
            'source' => $this->source->toArray(),
            'revision' => $this->revision,
            'assistant' => $this->target->assistant,
            'destination_revision' => $this->target->policyRevision,
            'audience_policy' => 'agentools.initial-text.v1',
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        if ($this->version === self::VERSION_LEGACY) {
            return [
                'version' => self::VERSION_LEGACY,
                'tenant' => $this->tenant,
                'origin' => $this->origin->value,
                'space' => $this->space->value,
                'event_id' => $this->eventId,
                'family' => $this->family,
                'source' => $this->source->toArray(),
                'revision' => $this->revision,
                'assistant' => $this->target->assistant,
                'destination_revision' => $this->target->policyRevision,
                'audience_policy' => 'agentools.initial-text.v1',
            ];
        }

        return [
            'version' => self::VERSION_CURRENT,
            'tenant' => $this->tenant,
            'origin' => $this->origin->value,
            'space' => $this->space->value,
            'event_id' => $this->eventId,
            'trigger_key' => $this->triggerKey,
            'family' => $this->family,
            'source' => $this->source->toArray(),
            'revision' => $this->revision,
            'assistant' => $this->target->assistant,
            'destination_revision' => $this->target->policyRevision,
            'audience_policy' => 'agentools.initial-text.v1',
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $version = $data['version'] ?? null;

        if ($version === self::VERSION_LEGACY) {
            Shape::keys($data, ['version', 'tenant', 'origin', 'space', 'event_id', 'family', 'source', 'revision',
                'assistant', 'destination_revision', 'audience_policy']);

            if ((! is_string($data['tenant']) && $data['tenant'] !== null)
                || ! is_int($data['revision']) || $data['audience_policy'] !== 'agentools.initial-text.v1') {
                throw new BridgeFailure('INPUT_INVALID');
            }

            return new self($data['tenant'], SpaceId::from(Shape::id($data['origin'])), SpaceId::from(Shape::id($data['space'])),
                Shape::id($data['event_id']), Shape::id($data['family']), SourceReference::fromArray(Shape::record($data['source'])),
                $data['revision'], new IncomingTarget(Shape::id($data['assistant']), Shape::id($data['destination_revision'])),
                triggerKey: null, version: self::VERSION_LEGACY);
        }

        if ($version !== self::VERSION_CURRENT) {
            throw new BridgeFailure('INPUT_INVALID');
        }

        Shape::keys($data, ['version', 'tenant', 'origin', 'space', 'event_id', 'trigger_key', 'family', 'source', 'revision',
            'assistant', 'destination_revision', 'audience_policy']);

        if ((! is_string($data['tenant']) && $data['tenant'] !== null)
            || ! is_int($data['revision']) || $data['audience_policy'] !== 'agentools.initial-text.v1') {
            throw new BridgeFailure('INPUT_INVALID');
        }

        return new self($data['tenant'], SpaceId::from(Shape::id($data['origin'])), SpaceId::from(Shape::id($data['space'])),
            Shape::id($data['event_id']), Shape::id($data['family']), SourceReference::fromArray(Shape::record($data['source'])),
            $data['revision'], new IncomingTarget(Shape::id($data['assistant']), Shape::id($data['destination_revision'])),
            triggerKey: Shape::id($data['trigger_key']), version: self::VERSION_CURRENT);
    }
}
