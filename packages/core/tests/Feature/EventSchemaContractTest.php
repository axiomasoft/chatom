<?php

declare(strict_types=1);

use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\EventEnvelope;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Http\Internal\Contract\EventContractFiles;
use Chatom\Testkit\ContractSchema;
use Opis\JsonSchema\Validator;

it('registers every P06 family once and validates a string-id fixture', function (): void {
    $families = app(EventFamilyRegistry::class)->all();
    $names = array_map(fn ($family) => $family->family, $families);

    expect($names)->toHaveCount(count(array_unique($names)))
        ->and(app(EventFamilyRegistry::class)->findFamily('message.sent')?->wireKey)->toBe('message.created')
        ->and(app(EventFamilyRegistry::class)->findFamily('message.edited')?->wireKey)->toBe('message.updated')
        ->and(app(EventFamilyRegistry::class)->findFamily('messages.read')?->wireKey)->toBe('message.read');

    foreach ($families as $family) {
        expect(is_file(EventContractFiles::schema($family->schema)))->toBeTrue()
            ->and($family->schemaVersion)->toBe(1)
            ->and($family->revisionScope)->not->toBe('event_id');

        if ($family->kind === EventKind::InProcess) {
            continue;
        }

        $data = fixtureData($family->schema);
        $envelope = EventEnvelope::wrap(
            wireKey: $family->wireKey,
            eventId: $family->wireKey.':fact-1',
            data: $data,
            space: 'default',
            actorId: '25f2b827-1f7f-fa7e-5a33-96421f54155f',
            occurredAt: '2026-09-24T10:00:00+00:00',
            resourceRevision: 3,
            channelPosition: 9,
            shared: $family->audience !== EventAudience::Viewer,
        );

        ContractSchema::assertFile(EventContractFiles::schema('envelope'), $envelope);
        ContractSchema::assertFile(EventContractFiles::schema($family->schema), $envelope['data']);
        expect($envelope['event_id'])->not->toBe($envelope['version'])
            ->and($envelope)->not->toHaveKey('checkpoint')
            ->and($envelope['resource_revision'])->not->toBe($envelope['version'])
            ->and($envelope['channel_position'])->not->toBe($envelope['resource_revision']);
    }
});

it('rejects a numeric id and a breaking shape', function (): void {
    $envelope = EventEnvelope::wrap(
        wireKey: 'message.created',
        eventId: 'message.created:1',
        data: [
            'id' => '1',
            'channel_id' => '2',
            'sender_id' => '3',
            'type' => 'regular',
        ],
        space: 'default',
        actorId: '3',
        occurredAt: '2026-09-24T10:00:00+00:00',
    );
    $broken = $envelope;
    $broken['data']['id'] = 1;

    expect(fn () => ContractSchema::assertFile(EventContractFiles::schema('message-created'), $broken['data']))
        ->toThrow(RuntimeException::class);

    $validator = new Validator;
    $schema = json_decode((string) file_get_contents(EventContractFiles::schema('envelope')), false);
    $foreign = json_decode(json_encode($envelope), false);
    $foreign->checkpoint = 'chatom-recovery.v1.default.1.1';
    expect($validator->validate($foreign, $schema)->isValid())->toBeFalse()
        ->and(app(EventFamilyRegistry::class)->unknownDisposition('poll.voted'))->toBe('ignore')
        ->and(app(EventFamilyRegistry::class)->unknownDisposition('message.created'))->toBe('fail_closed');
});

/**
 * @return array<string, mixed>
 */
function fixtureData(string $schema): array
{
    $id = '25f2b827-1f7f-fa7e-5a33-96421f54155f';

    return match ($schema) {
        'message-created' => ['id' => $id, 'channel_id' => $id, 'sender_id' => $id, 'type' => 'regular', 'body' => 'hi'],
        'message-updated' => ['id' => $id, 'channel_id' => $id, 'type' => 'regular', 'body' => 'hi', 'edited_at' => '2026-09-24T10:00:00+00:00'],
        'message-deleted' => ['id' => $id, 'channel_id' => $id, 'scope' => 'everyone'],
        'channel-created' => ['channel_id' => $id, 'type' => 'messaging', 'created_by' => $id],
        'channel-updated' => ['channel_id' => $id, 'name' => 'n'],
        'channel-archived' => ['channel_id' => $id, 'archived_at' => null],
        'member-added' => ['channel_id' => $id, 'user_id' => $id, 'role' => 'member'],
        'member-removed' => ['channel_id' => $id, 'user_id' => $id],
        'member-role_changed' => ['channel_id' => $id, 'user_id' => $id, 'role' => 'moderator', 'previous_role' => 'member'],
        'message-read' => ['channel_id' => $id, 'reader_id' => $id, 'last_read_message_id' => $id],
        'reaction-added', 'reaction-removed' => ['message_id' => $id, 'channel_id' => $id, 'emoji' => '👍', 'user_id' => $id, 'actor_id' => $id],
        'message-pinned' => ['channel_id' => $id, 'message_id' => $id, 'pinned_by' => $id],
        'message-unpinned' => ['channel_id' => $id, 'message_id' => $id],
        'extension-updated' => ['message_id' => $id, 'channel_id' => $id, 'instance_id' => $id, 'type' => 'poll', 'version' => 1, 'data' => ['tally' => 1], 'actor_id' => $id, 'idempotency_key' => null],
        'viewer-read' => ['channel_id' => $id, 'reader_id' => $id, 'last_read_message_id' => $id, 'unread_count' => 2],
        'viewer-extension-state' => ['message_id' => $id, 'channel_id' => $id, 'instance_id' => $id, 'type' => 'poll', 'version' => 1, 'viewer_state' => ['voted' => true], 'actor_id' => $id, 'idempotency_key' => null],
        'presence-changed' => ['actor_id' => $id, 'online' => true, 'last_seen_at' => null],
        'typing-started' => ['channel_id' => $id, 'user_id' => $id, 'ttl_seconds' => 5],
        'typing-stopped' => ['channel_id' => $id, 'user_id' => $id],
        default => [],
    };
}
