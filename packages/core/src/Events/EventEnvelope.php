<?php

declare(strict_types=1);

namespace Chatom\Events;

use Chatom\Attributes\Spi;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\Exceptions\UnknownEventException;

/**
 * D22 envelope. Identity fields stay distinct from data and from each other.
 *
 * event_id is the durable fact. version is the data schema. resource_revision
 * orders the entity. channel_position orders channel history. A recovery
 * checkpoint is never written here.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class EventEnvelope
{
    /** @var list<string> */
    public const array VIEWER_KEYS = [
        'unread_count',
        'viewer_state',
        'voted',
        'notifications',
        'muted_until',
        'last_read_at',
        'last_read_position',
    ];

    /** @var list<string> */
    public const array ENVELOPE_KEYS = [
        'event',
        'event_id',
        'version',
        'occurred_at',
        'space',
        'actor_id',
        'origin',
        'resource_revision',
        'channel_position',
        'data',
    ];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function wrap(
        string $wireKey,
        string $eventId,
        array $data,
        string $space,
        ?string $actorId,
        string $origin = 'human',
        ?string $occurredAt = null,
        ?int $resourceRevision = null,
        ?int $channelPosition = null,
        bool $shared = true,
    ): array {
        $family = app(EventFamilyRegistry::class)->requireWire($wireKey);

        if ($shared && ! $family->webhook && $family->kind !== EventKind::Ephemeral && $family->audience !== EventAudience::Viewer) {
            throw UnknownEventException::forWireKey($wireKey);
        }

        $payload = $shared ? self::sharedData($data) : $data;
        unset($payload['event_id'], $payload['checkpoint'], $payload['space']);

        $envelope = [
            'event' => $family->wireKey,
            'event_id' => $eventId,
            'version' => $family->schemaVersion,
            'occurred_at' => $occurredAt ?? now()->toIso8601String(),
            'space' => $space,
            'actor_id' => $actorId,
            'origin' => $origin,
            'data' => $payload,
        ];

        if ($resourceRevision !== null) {
            $envelope['resource_revision'] = $resourceRevision;
        }

        if ($channelPosition !== null) {
            $envelope['channel_position'] = $channelPosition;
        }

        return $envelope;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function sharedData(array $data): array
    {
        $shared = [];

        foreach ($data as $key => $value) {
            if (in_array($key, self::VIEWER_KEYS, true)) {
                continue;
            }

            $shared[$key] = $value;
        }

        return $shared;
    }
}
