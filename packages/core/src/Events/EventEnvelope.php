<?php

declare(strict_types=1);

namespace Chatom\Events;

use Carbon\CarbonImmutable;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Configuration\Internal\Settings\WireSettings;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\Exceptions\UnknownEventException;
use stdClass;

/**
 * CloudEvents 1.0 structured JSON. Actor identity and origin share one trusted ActorRef.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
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
        'specversion', 'id', 'source', 'type', 'time', 'datacontenttype', 'dataschema',
        'subject', 'chatomspace', 'chatomactor', 'chatomorigin', 'chatomrevision', 'chatomposition', 'data',
    ];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed|stdClass>
     */
    public static function wrap(
        EventFamily|string $wireKey,
        string $id,
        array $data,
        string $space,
        ?ActorRef $actor,
        ?string $subject = null,
        ?string $time = null,
        ?int $revision = null,
        ?int $position = null,
        bool $shared = true,
    ): array {
        $family = $wireKey instanceof EventFamily ? $wireKey : resolve(EventFamilyRegistry::class)->requireWire($wireKey);

        if ($shared && ! $family->webhook && $family->kind !== EventKind::Ephemeral && $family->audience !== EventAudience::Viewer) {
            throw UnknownEventException::forWireKey($family->wireKey);
        }

        $payload = $shared ? self::sharedData($data) : $data;
        unset($payload['event_id'], $payload['checkpoint'], $payload['space']);

        return [
            'specversion' => '1.0',
            'id' => $id,
            'source' => 'chatom://'.resolve(WireSettings::class)->appId.'/spaces/'.rawurlencode($space),
            'type' => $family->type(),
            'time' => CarbonImmutable::parse($time ?? 'now', 'UTC')->utc()->format('Y-m-d\\TH:i:s.v\\Z'),
            'datacontenttype' => 'application/json',
            'dataschema' => $family->dataschema(),
            ...($subject === null ? [] : ['subject' => $subject]),
            'chatomspace' => $space,
            ...($actor instanceof ActorRef ? ['chatomactor' => (string) $actor] : []),
            'chatomorigin' => $actor instanceof ActorRef ? resolve(ActorDirectory::class)->kindOf($actor)->value : 'system',
            ...($revision === null ? [] : ['chatomrevision' => $revision]),
            ...($position === null ? [] : ['chatomposition' => $position]),
            'data' => $payload === [] ? (object) [] : $payload,
        ];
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
