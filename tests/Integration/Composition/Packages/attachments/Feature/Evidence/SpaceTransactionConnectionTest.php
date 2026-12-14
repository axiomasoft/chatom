<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Operations\Internal\Contracts\OperationTransactions;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Data\SpaceDefinition;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Plugins\FixturePlugins;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

/**
 * Connection identity is diagnostic; domain-visible rows are acceptance.
 * SQLite file connections are the supported SQLite profile. PostgreSQL uses a
 * guarded schema on the test database. Read replicas are not consulted.
 */
afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();
});

function txnSender(): Actor
{
    return new class implements Actor
    {
        public function getChatomId(): string|int
        {
            return 'cccccccc-cccc-7ccc-cccc-cccccccccccc';
        }

        public function getChatomName(): string
        {
            return 'Txn User';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function txnBind(Space $space): void
{
    TransactionTestSpaceProvider::$definition = $space;
    $provider = TransactionTestSpaceProvider::class;
    $namespace = FixturePlugins::namespaceOf($provider);
    FixturePlugins::add(app(), $namespace, [['spaceDefinition', [new SpaceDefinition($space->getId(), $provider)]]]);
    ChatomConfig::override([]);
}

function txnSeat(Actor $sender): Channel
{
    $channel = TxnAlphaChannel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
    ]);

    TxnAlphaMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

it('opens the send transaction on the space connection and shares it with atomic queries', function (): void {
    IsolatedSpaceDatabase::register('space_alpha');

    $space = (new Space)
        ->id('alpha')->tablePrefix('chatom')
        ->connection('space_alpha')
        ->channelType('messaging')
        ->models([
            'channel' => TxnAlphaChannel::class,
            'member' => TxnAlphaMember::class,
            'message' => TxnAlphaMessage::class,
            'attachment' => TxnAlphaAttachment::class,
        ]);
    txnBind($space);
    $space = app(SpaceRegistry::class)->get($space->getId());
    (new SchemaFixtures)->migrate($space);

    $sender = txnSender();
    $channel = txnSeat($sender);
    $seen = (object) ['connection' => null, 'inTransaction' => false];

    DB::connection('space_alpha')->listen(function () use ($seen): void {
        $seen->connection = 'space_alpha';

        if (DB::connection('space_alpha')->transactionLevel() > 0) {
            $seen->inTransaction = true;
        }
    });

    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'named connection',
        space: 'alpha',
    ));

    expect($message->getConnectionName())->toBe('space_alpha')
        ->and($seen->connection)->toBe('space_alpha')
        ->and($seen->inTransaction)->toBeTrue()
        ->and(TxnAlphaMessage::query()->whereKey($message->getKey())->exists())->toBeTrue()
        ->and(Schema::connection('space_alpha')->hasTable('chatom_messages'))->toBeTrue();
});

it('rolls back declared space writes when a post-persist pipe fails', function (): void {
    IsolatedSpaceDatabase::register('space_alpha');

    $space = (new Space)
        ->id('alpha')->tablePrefix('chatom')
        ->connection('space_alpha')
        ->channelType('messaging')
        ->stage(StageDefinition::make('test.txn-boom')->for('message.send')->in(Phase::Project)->effects(Effects::Db)->handledBy(TxnBoomPipe::class))
        ->models([
            'channel' => TxnAlphaChannel::class,
            'member' => TxnAlphaMember::class,
            'message' => TxnAlphaMessage::class,
            'attachment' => TxnAlphaAttachment::class,
        ]);
    txnBind($space);
    $space = app(SpaceRegistry::class)->get($space->getId());
    (new SchemaFixtures)->migrate($space);

    $sender = txnSender();
    $channel = txnSeat($sender);

    expect(fn () => app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'must roll back',
        space: 'alpha',
    )))->toThrow(RuntimeException::class, 'boom after persist on named connection');

    expect(DB::connection('space_alpha')->table('chatom_messages')->count())->toBe(0);
});

it('binds after-commit callbacks to the space connection, not the default', function (): void {
    IsolatedSpaceDatabase::register('space_alpha');

    $space = (new Space)
        ->id('alpha')->tablePrefix('chatom')
        ->connection('space_alpha')
        ->channelType('messaging');
    txnBind($space);

    $fired = false;
    DB::connection('space_alpha')->beginTransaction();

    app(SpaceTransactions::class)->afterCommit($space->spaceId(), function () use (&$fired): void {
        $fired = true;
    });

    DB::connection('testing')->beginTransaction();
    DB::connection('testing')->commit();
    expect($fired)->toBeFalse();

    DB::connection('space_alpha')->commit();
    expect($fired)->toBeTrue();
});

it('cannot let a default-connection failure commit or roll back a custom-space transaction', function (): void {
    IsolatedSpaceDatabase::register('space_alpha');

    $space = (new Space)
        ->id('alpha')->tablePrefix('chatom')
        ->connection('space_alpha')
        ->channelType('messaging')
        ->models([
            'channel' => TxnAlphaChannel::class,
            'member' => TxnAlphaMember::class,
            'message' => TxnAlphaMessage::class,
            'attachment' => TxnAlphaAttachment::class,
        ]);
    txnBind($space);
    $space = app(SpaceRegistry::class)->get($space->getId());
    (new SchemaFixtures)->migrate($space);

    $sender = txnSender();
    $channel = txnSeat($sender);

    DB::connection('space_alpha')->beginTransaction();
    TxnAlphaMessage::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => (string) $sender->getChatomId(),
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'independent of default',
    ]);

    $testingLevel = DB::connection('testing')->transactionLevel();

    try {
        app(OperationTransactions::class)->transaction('testing', function (): void {
            throw new RuntimeException('default boom');
        });
    } catch (RuntimeException) {
    }

    DB::connection('space_alpha')->commit();

    expect(DB::connection('space_alpha')->table('chatom_messages')->count())->toBe(1)
        ->and(DB::connection('testing')->transactionLevel())->toBe($testingLevel);
});
