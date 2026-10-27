<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Contracts\ExtensionHandlerV2;
use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Data\NodeActionReadContext;
use Chatom\Documents\Internal\Services\ExtensionActionService;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Testkit\Internal\Services\ConcurrencyScenario;
use Chatom\Testkit\Internal\Services\CounterExtension;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Chatom\Testkit\Internal\Services\CounterHandler;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

function idemActor(string $id = '1de901d0-0001-4000-8000-000000000001'): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Idem';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function idemChannel(Actor $sender): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

function idemHarnessConfig(): array
{
    return TestDatabaseGuard::connectionConfigFromEnvironment();
}

/**
 * PersistMessage's unique-violation path must re-read the winner without using
 * an aborted PostgreSQL transaction. Correct: the loser is replayed.
 */
it('REG-N01: unique-violation loser re-reads the winner instead of 25P02', function (): void {
    $scenario = ConcurrencyScenario::open('reg-n01', idemHarnessConfig());
    $table = $scenario->createRaceTable();

    $outcomes = $scenario
        ->actor('A', [
            ['op' => 'begin'],
            // Hold the unique key before either actor leaves the barrier.
            ['op' => 'exec', 'sql' => "insert into {$table} (k, actor) values ('same-key', 'A')"],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            ['op' => 'commit'],
        ])
        ->actor('B', [
            ['op' => 'begin'],
            ['op' => 'arrive', 'barrier' => 'ready'],
            ['op' => 'wait_release', 'barrier' => 'ready'],
            [
                'op' => 'insert_or_replay',
                'insert' => "insert into {$table} (k, actor) values ('same-key', 'B')",
                'select' => "select actor from {$table} where k = 'same-key'",
            ],
            ['op' => 'commit'],
        ])
        ->run(releaseOrder: ['A', 'B']);

    expect($outcomes['A']->backendPid)->not->toBe($outcomes['B']->backendPid)
        ->and($outcomes['A']->status)->toBe('committed')
        ->and($outcomes['B']->status.' sqlstate='.($outcomes['B']->sqlstate ?? 'none'))->toBe('replayed sqlstate=none');

    $count = (int) $scenario->coordinator()->query("select count(*) from {$table}")->fetchColumn();
    expect($count)->toBe(1);
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);

/**
 * Sequential same-key same-fingerprint replay must not create a second message
 * or a second delivery intent.
 */
it('REG-CH-002: same-key replay does not create a second message or outbox row', function (): void {
    $sender = idemActor('1de901d0-0002-4000-8000-000000000002');
    $channel = idemChannel($sender);
    $payload = new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'idempotent-body',
        clientMessageId: 'client-key-ch002',
    );

    $first = app(MessageService::class)->send($payload);
    $second = app(MessageService::class)->send($payload);

    expect((string) $second->getKey())->toBe((string) $first->getKey())
        ->and(Message::query()->count())->toBe(1)
        ->and(OutboxMessage::query()->count())->toBe(1);
});

/**
 * Same idempotency key with a different intent is a conflict, not a silent
 * replay of the first payload.
 */
it('REG-CH-003: same key with a different body is a conflict and writes nothing', function (): void {
    $sender = idemActor('1de901d0-0003-4000-8000-000000000003');
    $channel = idemChannel($sender);

    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'original-intent',
        clientMessageId: 'client-key-ch003',
    ));

    $conflicted = false;

    try {
        app(MessageService::class)->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: 'different-intent',
            clientMessageId: 'client-key-ch003',
        ));
    } catch (Throwable) {
        $conflicted = true;
    }

    expect($conflicted)->toBeTrue()
        ->and(Message::query()->count())->toBe(1)
        ->and(Message::query()->value('body'))->toBe('original-intent');
});

/**
 * A cache claim that survives a rolled-back handler is not a committed receipt.
 * Correct: retry of the same key after rollback still applies the action.
 */
it('REG-N03: rolled-back extension claim does not short-circuit the retry', function (): void {
    CounterExtensionFixture::install();

    try {
        app()->bind(CounterHandler::class, RegN03BoomHandler::class);

        $sender = idemActor('1de901d0-0003-4000-8000-000000000013');
        $channel = idemChannel($sender);
        $message = app(MessageService::class)->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: MessageDocument::fromArray([
                'type' => 'doc',
                'content' => [[
                    'type' => 'extension',
                    'attrs' => [
                        'ext' => CounterExtensionFixture::SLUG,
                        'instanceId' => 'cnt-n03',
                        'version' => 1,
                        'fallbackText' => '[counter]',
                        'data' => ['label' => 'Votes', 'count' => 0],
                    ],
                ]],
            ]),
        ));

        $service = app(ExtensionActionService::class);

        try {
            $service->act(
                message: $message,
                instanceId: 'cnt-n03',
                actionId: 'increment',
                value: null,
                actor: $sender,
                idempotencyKey: 'n03-key',
                space: 'default',
            );
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toContain('REG-N03 handler boom');
        }

        app()->offsetUnset(CounterHandler::class);

        $retry = $service->act(
            message: $message->fresh() ?? $message,
            instanceId: 'cnt-n03',
            actionId: 'increment',
            value: null,
            actor: $sender,
            idempotencyKey: 'n03-key',
            space: 'default',
        );

        expect($retry['voted'] ?? false)->toBeTrue()
            ->and(CounterExtension::query()->where('instance_id', 'cnt-n03')->firstOrFail()->getAttribute('data')['count'] ?? 0)->toBe(1);
    } finally {
        CounterExtensionFixture::uninstall();
    }
});

final class RegN03BoomHandler implements ExtensionHandlerV2
{
    public function handle(NodeActionContext $context): ExtensionActionResult
    {
        throw new RuntimeException('REG-N03 handler boom after cache claim');
    }

    public function projectAction(NodeActionReadContext $context): NodeActionProjection
    {
        throw new RuntimeException('An uncommitted failing handler has no replay projection.');
    }
}
