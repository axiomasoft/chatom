<?php

declare(strict_types=1);

namespace Chatom\Events;

use Chatom\Attributes\Spi;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\Exceptions\UnknownEventException;
use Chatom\Outbox\Enums\OutboxEvent;

/**
 * Exactly one row per P06 family. Wire keys stay the live WebhookEvent names.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class EventFamilyRegistry
{
    /** @var array<string, EventFamily>|null */
    private static ?array $byWire = null;

    /** @var array<string, EventFamily>|null */
    private static ?array $byFamily = null;

    /**
     * @return list<EventFamily>
     */
    public static function all(): array
    {
        return array_values(self::byFamily());
    }

    public static function findWire(string $wireKey): ?EventFamily
    {
        return self::byWire()[$wireKey] ?? null;
    }

    public static function requireWire(string $wireKey): EventFamily
    {
        return self::findWire($wireKey) ?? throw UnknownEventException::forWireKey($wireKey);
    }

    public static function findFamily(string $family): ?EventFamily
    {
        return self::byFamily()[$family] ?? null;
    }

    /**
     * Additive unknown keys are ignored. A known key with a foreign shape fails closed.
     */
    public static function unknownDisposition(string $wireKey): string
    {
        return self::findWire($wireKey) instanceof EventFamily ? 'fail_closed' : 'ignore';
    }

    /**
     * @return array<string, EventFamily>
     */
    private static function byWire(): array
    {
        self::boot();

        return self::$byWire ?? [];
    }

    /**
     * @return array<string, EventFamily>
     */
    private static function byFamily(): array
    {
        self::boot();

        return self::$byFamily ?? [];
    }

    private static function boot(): void
    {
        if (self::$byFamily !== null) {
            return;
        }

        $rows = [
            self::fact('message.sent', OutboxEvent::MessageCreated->value, 'message', 'snapshot'),
            self::fact('message.edited', OutboxEvent::MessageUpdated->value, 'message', 'snapshot'),
            self::fact('message.deleted', OutboxEvent::MessageDeleted->value, 'message', 'snapshot'),
            self::fact('channel.created', OutboxEvent::ChannelCreated->value, 'channel', 'snapshot'),
            self::fact('channel.updated', OutboxEvent::ChannelUpdated->value, 'channel', 'snapshot'),
            self::fact('channel.archived', OutboxEvent::ChannelArchived->value, 'channel', 'snapshot'),
            self::fact('member.added', OutboxEvent::MemberAdded->value, 'membership', 'snapshot'),
            self::fact('member.removed', OutboxEvent::MemberRemoved->value, 'membership', 'snapshot'),
            self::fact('member.role_changed', OutboxEvent::MemberRoleChanged->value, 'membership', 'snapshot'),
            self::fact('messages.read', OutboxEvent::MessageRead->value, 'read_mark', 'snapshot'),
            self::fact('reaction.added', OutboxEvent::ReactionAdded->value, 'reaction', 'snapshot'),
            self::fact('reaction.removed', OutboxEvent::ReactionRemoved->value, 'reaction', 'snapshot'),
            self::fact('message.pinned', OutboxEvent::MessagePinned->value, 'pin', 'snapshot'),
            self::fact('message.unpinned', OutboxEvent::MessageUnpinned->value, 'pin', 'snapshot'),
            self::fact('extension.updated', OutboxEvent::ExtensionUpdated->value, 'extension', 'snapshot'),
            new EventFamily(
                family: 'viewer.read',
                wireKey: 'viewer.read',
                kind: EventKind::ViewerProjection,
                audience: EventAudience::Viewer,
                webhook: false,
                schema: 'viewer-read',
                revisionScope: 'read_mark',
                recovery: 'snapshot',
            ),
            new EventFamily(
                family: 'viewer.extension_state',
                wireKey: 'viewer.extension_state',
                kind: EventKind::ViewerProjection,
                audience: EventAudience::Viewer,
                webhook: false,
                schema: 'viewer-extension-state',
                revisionScope: 'extension',
                recovery: 'snapshot',
            ),
            new EventFamily(
                family: 'presence.changed',
                wireKey: 'presence.changed',
                kind: EventKind::Ephemeral,
                audience: EventAudience::Presence,
                webhook: false,
                schema: 'presence-changed',
                revisionScope: 'none',
                recovery: 'none',
            ),
            new EventFamily(
                family: 'typing.started',
                wireKey: 'typing.started',
                kind: EventKind::Ephemeral,
                audience: EventAudience::Presence,
                webhook: false,
                schema: 'typing-started',
                revisionScope: 'none',
                recovery: 'none',
            ),
            new EventFamily(
                family: 'typing.stopped',
                wireKey: 'typing.stopped',
                kind: EventKind::Ephemeral,
                audience: EventAudience::Presence,
                webhook: false,
                schema: 'typing-stopped',
                revisionScope: 'none',
                recovery: 'none',
            ),
            new EventFamily(
                family: 'message.sending',
                wireKey: 'message.sending',
                kind: EventKind::InProcess,
                audience: EventAudience::Process,
                webhook: false,
                schema: 'message-sending',
                revisionScope: 'none',
                recovery: 'not_recovered',
            ),
        ];

        $byFamily = [];
        $byWire = [];

        foreach ($rows as $row) {
            $byFamily[$row->family] = $row;
            $byWire[$row->wireKey] = $row;
        }

        self::$byFamily = $byFamily;
        self::$byWire = $byWire;
    }

    private static function fact(string $family, string $wireKey, string $scope, string $recovery): EventFamily
    {
        return new EventFamily(
            family: $family,
            wireKey: $wireKey,
            kind: EventKind::DomainFact,
            audience: EventAudience::Shared,
            webhook: true,
            schema: str_replace('.', '-', $wireKey),
            revisionScope: $scope,
            recovery: $recovery,
        );
    }
}
