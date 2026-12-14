<?php

declare(strict_types=1);

use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Outbox\Internal\OutboxRelay;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Plugins\FixturePlugins;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaChannel;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMember;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * The contract of OutboxConsumer::consume(): it runs inside the transaction of the space that holds the event, on the
 * connection of the Space it is handed, and its answer decides the status of the event (`fanned` or `settled`). The
 * spy records what it sees at the moment of the call.
 */
uses(RefreshDatabase::class);

const OCC_CONNECTION = 'occ_alpha';

beforeEach(function (): void {
    $this->bootedSpaces = app(SpaceRegistry::class);
});

afterEach(function (): void {
    app()->instance(SpaceRegistry::class, $this->bootedSpaces);
    IsolatedSpaceDatabase::tearDown();
});

/** Registers a consumer that records, at the call, the transaction level and the connection of the space it is handed. */
function occSpy(bool $answer = true): OutboxConsumer
{
    $spy = new class($answer) implements OutboxConsumer
    {
        /** @var list<array{level: int, connection: string, space_connection: string, space: string, event_id: string}> */
        public array $calls = [];

        public ?string $failEventId = null;

        public function __construct(public bool $answer) {}

        public function key(): string
        {
            return 'contract.spy';
        }

        public function consume(Space $space, OutboxRecord $record): bool
        {
            $connection = app(SpaceTransactions::class)->connection($space->spaceId());
            $this->calls[] = [
                'level' => $connection->transactionLevel(),
                'connection' => (string) $connection->getName(),
                'space_connection' => $space->connectionName(),
                'space' => $space->getId(),
                'event_id' => $record->eventId,
            ];

            if ($record->eventId === $this->failEventId) {
                throw new RuntimeException('consumer page failure');
            }

            return $this->answer;
        }
    };
    $class = $spy::class;
    app()->instance($class, $spy);
    $namespace = FixturePlugins::namespaceOf($class);
    app()->instance($class, $spy);
    FixturePlugins::add(app(), $namespace, [['outboxConsumerDefinition', [new OutboxConsumerDefinition('contract.spy', $class)]]]);

    return $spy;
}

/** A bigint space "alpha" on a connection of its own, migrated. */
function occAlphaSpace(): Space
{
    IsolatedSpaceDatabase::register(OCC_CONNECTION);

    $alpha = (new Space)->id('alpha')->idStrategy('bigint')->tablePrefix('alpha_chat')->connection(OCC_CONNECTION)
        ->channelType('messaging')->features(['attachments' => false])
        ->models(['channel' => AlphaChannel::class, 'member' => AlphaMember::class, 'message' => AlphaMessage::class]);
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $alpha)->get('alpha');
    (new SchemaFixtures)->migrate($space);

    return $space;
}

it('calls a consumer inside a transaction on the connection of the default space', function (): void {
    $spy = occSpy();
    $space = app(SpaceRegistry::class)->get('default');

    app(OutboxWriter::class)->stage($space, 'message.created', 'contract:default', []);

    expect($spy->calls)->toHaveCount(1)
        ->and($spy->calls[0]['level'])->toBeGreaterThanOrEqual(1)
        ->and($spy->calls[0]['connection'])->toBe($space->connectionName())
        ->and($spy->calls[0]['space_connection'])->toBe($space->connectionName())
        ->and($spy->calls[0]['event_id'])->toBe('contract:default');
});

it('calls a consumer on the connection of its own space, not on the default one', function (): void {
    $spy = occSpy();
    $space = occAlphaSpace();

    app(OutboxWriter::class)->stage($space, 'message.created', 'contract:alpha', []);

    expect($space->connectionName())->toBe(OCC_CONNECTION)->not->toBe(DB::getDefaultConnection())
        ->and($spy->calls)->toHaveCount(1)
        ->and($spy->calls[0]['level'])->toBeGreaterThanOrEqual(1)
        ->and($spy->calls[0]['connection'])->toBe(OCC_CONNECTION)
        ->and($spy->calls[0]['space'])->toBe('alpha')
        ->and(DB::connection(OCC_CONNECTION)->table('alpha_chat_outbox')->where('event_id', 'contract:alpha')->value('status'))->toBe('fanned');
});

it('stays inside the transaction of the caller when one is already open', function (): void {
    $spy = occSpy();
    $space = app(SpaceRegistry::class)->get('default');
    $connection = app(SpaceTransactions::class)->connection($space->spaceId());
    $outer = $connection->transactionLevel();

    $connection->transaction(function () use ($space): void {
        app(OutboxWriter::class)->stage($space, 'message.created', 'contract:nested', []);
    });

    expect($spy->calls)->toHaveCount(1)
        ->and($spy->calls[0]['level'])->toBeGreaterThan($outer);
});

it('settles an event the consumer declines and fans one it takes', function (): void {
    $spy = occSpy(answer: false);
    $space = app(SpaceRegistry::class)->get('default');
    $writer = app(OutboxWriter::class);

    $declined = $writer->stage($space, 'message.created', 'contract:declined', []);

    $spy->answer = true;
    $taken = $writer->stage($space, 'message.created', 'contract:taken', []);

    expect($declined->status)->toBe('settled')->and($declined->consumers)->not->toContain('contract.spy')
        ->and($taken->status)->toBe('fanned')->and($taken->consumers)->toContain('contract.spy');
});

it('rolls back the whole claimed page when a later consumer fails', function (): void {
    $spy = occSpy();
    $spy->failEventId = 'contract:page-second';
    foreach (['contract:page-first', $spy->failEventId] as $eventId) {
        OutboxMessage::query()->create([
            'event_id' => $eventId,
            'space' => 'default',
            'event' => 'contract.page',
            'payload' => [],
            'available_at' => now()->subMinute(),
            'status' => 'pending',
            'attempts' => 0,
        ]);
    }

    expect(fn () => app(OutboxRelay::class)->process(100))->toThrow(RuntimeException::class, 'consumer page failure')
        ->and(array_column($spy->calls, 'event_id'))->toBe(['contract:page-first', 'contract:page-second'])
        ->and(OutboxMessage::query()->whereIn('event_id', ['contract:page-first', 'contract:page-second'])->pluck('status')->all())->toBe(['pending', 'pending'])
        ->and(OutboxMessage::query()->whereIn('event_id', ['contract:page-first', 'contract:page-second'])->whereNotNull('dispatched_at')->exists())->toBeFalse();
});
