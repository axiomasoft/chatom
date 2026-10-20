<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Configuration\Internal\Settings\WireSettings;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\EventEnvelope;
use Chatom\Events\EventFamily;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Events\Exceptions\UnknownEventException;
use Chatom\Events\Internal\ContainerEventEnvelopeFactory;
use Illuminate\Http\Request;

/**
 * The envelope is a value object; the factory finds the family, reads the app id from the wire settings and the origin
 * from the actor directory. Its toArray() is the wire form, byte for byte what the static wrap() returned.
 */
const EEF_ACTOR_ID = '25f2b827-1f7f-fa7e-5a33-96421f54155f';

function eventEnvelopeFactoryFixture(ActorKind $kind = ActorKind::Human, ?EventFamily $extra = null): EventEnvelopeFactory
{
    $actors = new class($kind) implements ActorDirectory
    {
        public function __construct(private readonly ActorKind $kind) {}

        public function resolve(ActorRef $ref): Actor
        {
            throw new LogicException('Not used by the envelope.');
        }

        public function resolveMany(array $refs): array
        {
            return [];
        }

        public function refOf(Actor $actor): ActorRef
        {
            throw new LogicException('Not used by the envelope.');
        }

        public function kindOf(ActorRef $ref): ActorKind
        {
            return $this->kind;
        }

        public function authenticate(Request $request): ?ActorRef
        {
            return null;
        }
    };

    return new ContainerEventEnvelopeFactory(
        new EventFamilyRegistry([...EventFamilyRegistry::withDefaults()->all(), ...($extra instanceof EventFamily ? [$extra] : [])]),
        new WireSettings('laravel'),
        $actors,
    );
}

function eventEnvelopeViewerFamily(string $wireKey, EventAudience $audience, EventKind $kind): EventFamily
{
    return new EventFamily($wireKey, $wireKey, $kind, $audience, $wireKey, 'message', 'snapshot', owner: 'acme', viewerFields: ['voted']);
}

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('builds the wire form of a shared fact from the given id and time', function (): void {
    $actor = ActorRef::of('user', EEF_ACTOR_ID);
    $envelope = eventEnvelopeFactoryFixture()->wrap(
        wireKey: 'message.created',
        id: 'message.created:m-1',
        data: ['id' => 'm-1', 'channel_id' => 'c-1', 'sender' => get_object_vars($actor), 'type' => 'regular', 'body' => 'hi'],
        space: 'default',
        actor: $actor,
        subject: 'channels/c-1',
        time: '2026-10-04T12:34:56.789+03:00',
        revision: 2,
        position: 3,
    );

    expect($envelope)->toBeInstanceOf(EventEnvelope::class)
        ->and($envelope->toArray())->toBe([
            'specversion' => '1.0',
            'id' => 'message.created:m-1',
            'source' => 'chatom://laravel/spaces/default',
            'type' => 'chatom.message.created',
            'time' => '2026-10-04T09:34:56.789Z',
            'datacontenttype' => 'application/json',
            'dataschema' => 'urn:chatom:event:chatom.message.created:1',
            'subject' => 'channels/c-1',
            'chatomspace' => 'default',
            'chatomactor' => 'user:'.EEF_ACTOR_ID,
            'chatomorigin' => 'human',
            'chatomrevision' => 2,
            'chatomposition' => 3,
            'data' => ['id' => 'm-1', 'channel_id' => 'c-1', 'sender' => ['type' => 'user', 'id' => EEF_ACTOR_ID], 'type' => 'regular', 'body' => 'hi'],
        ])
        ->and(array_keys($envelope->toArray()))->toBe(EventEnvelope::ENVELOPE_KEYS)
        ->and($envelope->time)->toBe('2026-10-04T09:34:56.789Z')
        ->and($envelope->chatomorigin)->toBe('human');
});

it('reads the time from the clock when none is given', function (): void {
    CarbonImmutable::setTestNow('2026-10-20T08:00:00.123+00:00');

    $envelope = eventEnvelopeFactoryFixture()->wrap('channel.archived', 'channel.archived:c-1', ['channel_id' => 'c-1', 'archived_at' => null], 'default', null);

    expect($envelope->time)->toBe('2026-10-20T08:00:00.123Z');
});

it('keeps the optional attributes and the actor out of the wire form when they are absent', function (): void {
    $envelope = eventEnvelopeFactoryFixture()->wrap(
        wireKey: 'channel.archived',
        id: 'system-1',
        data: ['channel_id' => 'c-1', 'archived_at' => null],
        space: 'default',
        actor: null,
        time: '2026-09-24T10:00:00+00:00',
    );

    expect($envelope->toArray())->toBe([
        'specversion' => '1.0',
        'id' => 'system-1',
        'source' => 'chatom://laravel/spaces/default',
        'type' => 'chatom.channel.archived',
        'time' => '2026-09-24T10:00:00.000Z',
        'datacontenttype' => 'application/json',
        'dataschema' => 'urn:chatom:event:chatom.channel.archived:1',
        'chatomspace' => 'default',
        'chatomorigin' => 'system',
        'data' => ['channel_id' => 'c-1', 'archived_at' => null],
    ])
        ->and($envelope->subject)->toBeNull()
        ->and($envelope->chatomactor)->toBeNull()
        ->and($envelope->chatomrevision)->toBeNull()
        ->and($envelope->chatomposition)->toBeNull();
});

it('derives the origin of an actor from the directory and encodes the space in the source', function (): void {
    $envelope = eventEnvelopeFactoryFixture(ActorKind::Agent)->wrap('message.created', 'fact-1', ['id' => '1'], 'my space', ActorRef::of('bot', '1'));

    expect($envelope->chatomorigin)->toBe('agent')
        ->and($envelope->chatomactor)->toBe('bot:1')
        ->and($envelope->chatomspace)->toBe('my space')
        ->and($envelope->source)->toBe('chatom://laravel/spaces/my%20space');
});

it('sends an empty data as the JSON object and drops the keys the wire never carries', function (): void {
    $factory = eventEnvelopeFactoryFixture();
    $empty = $factory->wrap('channel.archived', 'archived-1', [], 'default', null, time: '2026-09-24T10:00:00+00:00');
    $stripped = $factory->wrap('channel.archived', 'archived-2', ['event_id' => 'e', 'checkpoint' => 'c', 'space' => 's'], 'default', null, time: '2026-09-24T10:00:00+00:00');

    expect($empty->data)->toBe([])
        ->and($empty->toArray()['data'])->toBeInstanceOf(stdClass::class)
        ->and(json_encode($empty->toArray()))->toContain('"data":{}')
        ->and($stripped->data)->toBe([])
        ->and($stripped->toArray()['data'])->toEqual((object) []);
});

it('lets a private envelope carry the viewer fields a shared envelope must not', function (): void {
    $family = eventEnvelopeViewerFamily('acme.vote.cast', EventAudience::Shared, EventKind::DomainFact);
    $factory = eventEnvelopeFactoryFixture(extra: $family);
    $actor = ActorRef::of('user', EEF_ACTOR_ID);
    $full = ['message_id' => 'm-1', 'tally' => 3, 'voted' => true];

    expect(fn () => $factory->wrap($family, 'acme.vote.cast:1', $full, 'default', $actor))
        ->toThrow(LogicException::class, 'Shared envelope of [acme.vote.cast] carries the viewer field [voted].')
        ->and(fn () => $factory->wrap('acme.vote.cast', 'acme.vote.cast:1', $full, 'default', $actor))
        ->toThrow(LogicException::class, 'viewer field [voted]')
        ->and($factory->wrap($family, 'acme.vote.cast:1', EventEnvelope::sharedData($family, $full), 'default', $actor)->data)
        ->toBe(['message_id' => 'm-1', 'tally' => 3])
        ->and($factory->wrap($family, 'acme.vote.cast:1', $full, 'default', $actor, shared: false)->data)
        ->toBe($full);
});

it('refuses a process event in a shared envelope and an unknown wire key', function (): void {
    $family = eventEnvelopeViewerFamily('acme.internal.step', EventAudience::Process, EventKind::InProcess);
    $factory = eventEnvelopeFactoryFixture(extra: $family);

    expect(fn () => $factory->wrap($family, 'step-1', ['step' => 1], 'default', null))
        ->toThrow(UnknownEventException::class)
        ->and(fn () => $factory->wrap('acme.internal.step', 'step-1', ['step' => 1], 'default', null))
        ->toThrow(UnknownEventException::class)
        ->and($factory->wrap($family, 'step-1', ['step' => 1], 'default', null, shared: false)->type)
        ->toBe('chatom.acme.internal.step')
        ->and(fn () => $factory->wrap('acme.unknown', 'x-1', [], 'default', null, shared: false))
        ->toThrow(UnknownEventException::class);
});

it('is a readonly value object whose properties are the envelope keys', function (): void {
    $reflection = new ReflectionClass(EventEnvelope::class);

    expect($reflection->isReadOnly())->toBeTrue()
        ->and($reflection->isFinal())->toBeTrue()
        ->and(array_map(static fn (ReflectionProperty $property): string => $property->getName(), $reflection->getProperties()))
        ->toBe(EventEnvelope::ENVELOPE_KEYS);
});
