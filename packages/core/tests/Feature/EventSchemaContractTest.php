<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Settings\WireSettings;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\EventEnvelope;
use Chatom\Events\EventFamily;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Http\Internal\Contract\EventContractFiles;
use Chatom\Testkit\ContractSchema;
use Opis\JsonSchema\Validator;

it('registers every event family once and validates a string-id fixture', function (): void {
    $families = app(EventFamilyRegistry::class)->all();
    $names = array_map(fn ($family) => $family->family, $families);

    expect($names)->toHaveCount(count(array_unique($names)))
        ->and(app(EventFamilyRegistry::class)->findFamily('message.sent')?->wireKey)->toBe('message.created')
        ->and(app(EventFamilyRegistry::class)->findFamily('message.edited')?->wireKey)->toBe('message.updated')
        ->and(app(EventFamilyRegistry::class)->findFamily('messages.read')?->wireKey)->toBe('message.read');

    foreach ($families as $family) {
        expect(is_file(EventContractFiles::schema($family)))->toBeTrue()
            ->and($family->schemaVersion)->toBe(1)
            ->and($family->revisionScope)->not->toBe('event_id');

        if ($family->kind === EventKind::InProcess) {
            continue;
        }

        $data = fixtureData($family->schema);
        $envelope = app(EventEnvelopeFactory::class)->wrap(
            wireKey: $family->wireKey,
            id: $family->wireKey.':fact-1',
            data: $data,
            space: 'default',
            actor: ActorRef::of('user', '25f2b827-1f7f-fa7e-5a33-96421f54155f'),
            time: '2026-09-24T10:00:00+00:00',
            revision: 3,
            position: 9,
            shared: $family->audience !== EventAudience::Viewer,
        )->toArray();

        ContractSchema::assertFile(EventContractFiles::schema('envelope'), $envelope);
        ContractSchema::assertFile(EventContractFiles::schema($family), $envelope['data']);
        expect($envelope['id'])->not->toBe($family->schemaVersion)
            ->and($envelope)->not->toHaveKey('checkpoint')
            ->and($envelope['chatomrevision'])->not->toBe($family->schemaVersion)
            ->and($envelope['chatomposition'])->not->toBe($envelope['chatomrevision']);
    }
});

it('rejects a numeric id and a breaking shape', function (): void {
    $envelope = app(EventEnvelopeFactory::class)->wrap(
        wireKey: 'message.created',
        id: 'message.created:1',
        data: [
            'id' => '1',
            'channel_id' => '2',
            'sender' => ['type' => 'user', 'id' => '3'],
            'type' => 'regular',
        ],
        space: 'default',
        actor: ActorRef::of('user', '3'),
        time: '2026-09-24T10:00:00+00:00',
    )->toArray();
    $broken = $envelope;
    $broken['data']['id'] = 1;

    expect(fn () => ContractSchema::assertFile(EventContractFiles::schema('message.created'), $broken['data']))
        ->toThrow(RuntimeException::class);

    $validator = new Validator;
    $schema = json_decode((string) file_get_contents(EventContractFiles::schema('envelope')), false);
    $foreign = json_decode(json_encode($envelope), false);
    $foreign->checkpoint = 'chatom-recovery.v1.default.1.1';
    expect($validator->validate($foreign, $schema)->isValid())->toBeTrue();
    expect(fn () => ContractSchema::assertNoUndeclared(EventContractFiles::schema('envelope'), $foreign))->toThrow(RuntimeException::class);
    expect(true)->toBeTrue()
        ->and(app(EventFamilyRegistry::class)->unknownDisposition('poll.voted'))->toBe('ignore')
        ->and(app(EventFamilyRegistry::class)->unknownDisposition('message.created'))->toBe('fail_closed');
});

/**
 * @return array<string, mixed>
 */
function fixtureData(string $schema): array
{
    $id = '25f2b827-1f7f-fa7e-5a33-96421f54155f';

    $actor = ['type' => 'user', 'id' => $id];

    return match ($schema) {
        'message.created' => ['id' => $id, 'channel_id' => $id, 'sender' => $actor, 'type' => 'regular', 'body' => 'hi'],
        'message.updated' => ['id' => $id, 'channel_id' => $id, 'type' => 'regular', 'body' => 'hi', 'edited_at' => '2026-09-24T10:00:00+00:00'],
        'message.deleted' => ['id' => $id, 'channel_id' => $id, 'scope' => 'everyone'],
        'message.hidden' => ['id' => $id, 'channel_id' => $id, 'status' => 'hidden'],
        'message.restored' => ['id' => $id, 'channel_id' => $id, 'status' => 'visible'],
        'channel.created' => ['channel_id' => $id, 'type' => 'messaging', 'created_by' => $actor],
        'channel.updated' => ['channel_id' => $id, 'name' => 'n'],
        'channel.archived' => ['channel_id' => $id, 'archived_at' => null],
        'member.added' => ['channel_id' => $id, 'member' => $actor, 'role' => 'member'],
        'member.removed' => ['channel_id' => $id, 'member' => $actor],
        'member.role_changed' => ['channel_id' => $id, 'member' => $actor, 'role' => 'moderator', 'previous_role' => 'member'],
        'message.read' => ['channel_id' => $id, 'reader' => $actor, 'last_read_message_id' => $id],
        'reaction.added', 'reaction.removed' => ['message_id' => $id, 'channel_id' => $id, 'emoji' => '👍', 'reactor' => $actor],
        'message.pinned' => ['channel_id' => $id, 'message_id' => $id, 'pinned_by' => $actor],
        'message.unpinned' => ['channel_id' => $id, 'message_id' => $id],
        'extension.updated' => ['message_id' => $id, 'channel_id' => $id, 'instance_id' => $id, 'type' => 'poll', 'version' => 1, 'data' => ['tally' => 1], 'actor' => $actor, 'idempotency_key' => null],
        'viewer.read' => ['channel_id' => $id, 'reader' => $actor, 'last_read_message_id' => $id, 'unread_count' => 2],
        'viewer.extension_state' => ['message_id' => $id, 'channel_id' => $id, 'instance_id' => $id, 'type' => 'poll', 'version' => 1, 'viewer_state' => ['voted' => true], 'actor' => $actor, 'idempotency_key' => null],
        'presence.changed' => ['actor' => $actor, 'online' => true, 'last_seen_at' => null],
        'typing.started' => ['channel_id' => $id, 'actor' => $actor, 'ttl_seconds' => 5],
        'typing.stopped' => ['channel_id' => $id, 'actor' => $actor],
        default => [],
    };
}

it('derives origin from the typed actor and orders optional CloudEvents attributes before data', function (): void {
    $actors = $this->createMock(ActorDirectory::class);
    $actors->method('kindOf')->willReturn(ActorKind::Agent);
    app()->instance(ActorDirectory::class, $actors);
    $actor = ActorRef::of('bot', '1');
    $envelopes = app(EventEnvelopeFactory::class);
    $payload = $envelopes->wrap('message.created', 'fact-1', ['sender' => get_object_vars($actor)], 'default', $actor,
        subject: 'channels/1', time: '2026-10-04T12:34:56.789+03:00', revision: 2, position: 3)->toArray();
    expect($payload['chatomorigin'])->toBe('agent')
        ->and($payload['chatomactor'])->toBe('bot:1')
        ->and($payload['time'])->toBe('2026-10-04T09:34:56.789Z')
        ->and(array_keys($payload))->toBe(EventEnvelope::ENVELOPE_KEYS);
    $system = $envelopes->wrap('channel.archived', 'system-1', ['channel_id' => '1', 'archived_at' => null], 'default', null)->toArray();
    expect($system['chatomorigin'])->toBe('system')->and($system)->not->toHaveKey('chatomactor');
    ContractSchema::assertFile(EventContractFiles::schema('envelope'), $system);
});

it('versions the type and schema URI together without changing v1 names', function (): void {
    $family = new EventFamily('acme.event', 'acme.event', EventKind::DomainFact, EventAudience::Shared, 'acme.event', 'message', 'snapshot', schemaVersion: 2, owner: 'acme');
    expect($family->type())->toBe('chatom.acme.event.v2')
        ->and($family->dataschema())->toBe('urn:chatom:event:chatom.acme.event.v2:2');
});

it('compiles the source app id from app.name and rejects invalid explicit values', function (): void {
    config(['app.name' => 'My Chat App']);
    $loader = app(DefinitionsLoader::class);
    expect($loader->compileWith([])->get(WireSettings::class)->appId)->toBe('my-chat-app');
    expect(fn () => $loader->compileWith(['chatom.wire.app_id' => 'INVALID / id']))
        ->toThrow(InvalidConfigurationException::class, 'chatom.wire.app_id');
    expect($loader->compileWith(['chatom.wire.app_id' => 'chat-2'])->get(WireSettings::class)->appId)->toBe('chat-2');
});
