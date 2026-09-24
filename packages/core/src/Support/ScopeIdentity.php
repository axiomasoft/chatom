<?php

declare(strict_types=1);

namespace Chatom\Support;

use Chatom\Exceptions\Configuration\StaleScopeException;

/**
 * Serializable panel/actor/operation scope (P03.4). Jobs and queued listeners
 * carry these scalars, then reload authoritative objects. Never holds Request,
 * Container, or live models.
 */
final readonly class ScopeIdentity
{
    public function __construct(
        public string $panelId,
        public string $actorId,
        public string $definitionDigest,
        public ?string $channelId = null,
        public ?string $objectId = null,
    ) {}

    /**
     * @return array{panel_id: string, actor_id: string, definition_digest: string, channel_id: string|null, object_id: string|null}
     */
    public function toArray(): array
    {
        return [
            'panel_id' => $this->panelId,
            'actor_id' => $this->actorId,
            'definition_digest' => $this->definitionDigest,
            'channel_id' => $this->channelId,
            'object_id' => $this->objectId,
        ];
    }

    /**
     * @param  array{panel_id?: mixed, actor_id?: mixed, definition_digest?: mixed, channel_id?: mixed, object_id?: mixed}  $payload
     */
    public static function fromArray(array $payload): self
    {
        $panelId = $payload['panel_id'] ?? null;
        $actorId = $payload['actor_id'] ?? null;
        $digest = $payload['definition_digest'] ?? null;

        if (! is_string($panelId) || $panelId === '' || ! is_string($actorId) || $actorId === '' || ! is_string($digest) || $digest === '') {
            throw new StaleScopeException('Serialized chatom scope is missing panel, actor or definition digest.');
        }

        $channelId = $payload['channel_id'] ?? null;
        $objectId = $payload['object_id'] ?? null;

        return new self(
            panelId: $panelId,
            actorId: $actorId,
            definitionDigest: $digest,
            channelId: is_string($channelId) && $channelId !== '' ? $channelId : null,
            objectId: is_string($objectId) && $objectId !== '' ? $objectId : null,
        );
    }
}
