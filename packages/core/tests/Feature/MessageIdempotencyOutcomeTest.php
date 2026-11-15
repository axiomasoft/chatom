<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Events\MessageSent;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Testkit\PipelineTesting;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    OutcomeAfterCommitStage::$scheduled = 0;
    OutcomeAfterCommitStage::$ran = 0;
    OutcomeFailureStage::$armed = false;
});

it('replays the same key and intent without a second message, child, or after-commit', function (): void {
    PipelineTesting::stage(app(), StageDefinition::make('test.after-commit')->for('message.send')->in(Phase::Project)->effects(Effects::Db)->handledBy(OutcomeAfterCommitStage::class));
    ChatomConfig::override([]);

    $sender = outcomeSender('136304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);
    $payload = new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'same-intent',
        clientMessageId: 'client-same',
    );

    $first = app(MessageService::class)->send($payload);
    $second = app(MessageService::class)->send($payload);

    expect((string) $second->getKey())->toBe((string) $first->getKey())
        ->and(Message::query()->count())->toBe(1)
        ->and(OutboxMessage::query()->count())->toBe(1)
        ->and(IdempotencyReceipt::query()->count())->toBe(1)
        ->and(IdempotencyReceipt::query()->value('state'))->toBe('committed')
        ->and(IdempotencyReceipt::query()->value('actor_type'))->toBe('user')
        ->and(IdempotencyReceipt::query()->value('outcome'))->toBe('created')
        ->and(IdempotencyReceipt::query()->value('delivery_intent_id'))->toBe('message.created:'.$first->getKey())
        ->and(OutcomeAfterCommitStage::$scheduled)->toBe(1)
        ->and(OutcomeAfterCommitStage::$ran)->toBe(1);
});

it('conflicts when the same key carries a different body and writes nothing new', function (): void {
    $sender = outcomeSender('236304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);

    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'original-intent',
        clientMessageId: 'client-conflict',
    ));

    expect(fn () => app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'different-intent',
        clientMessageId: 'client-conflict',
    )))->toThrow(ReceiptConflictException::class);

    expect(Message::query()->count())->toBe(1)
        ->and(Message::query()->value('body'))->toBe('original-intent')
        ->and(OutboxMessage::query()->count())->toBe(1)
        ->and(IdempotencyReceipt::query()->count())->toBe(1);
});

it('creates two messages for different keys with the same body', function (): void {
    $sender = outcomeSender('336304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);

    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'identical',
        clientMessageId: 'key-a',
    ));
    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'identical',
        clientMessageId: 'key-b',
    ));

    expect(Message::query()->count())->toBe(2)
        ->and(IdempotencyReceipt::query()->count())->toBe(2);
});

it('keeps sends without a client key as separate messages and writes no receipt', function (): void {
    $sender = outcomeSender('436304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);

    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'unkeyed',
    ));
    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'unkeyed',
    ));

    expect(Message::query()->count())->toBe(2)
        ->and(IdempotencyReceipt::query()->count())->toBe(0);
});

it('does not let two actors share a client key in one channel', function (): void {
    $first = outcomeSender('536304e6-b54e-47f0-ba31-897fcb5d783a');
    $second = outcomeSender('636304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($first);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $second->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $first,
        body: 'from-first',
        clientMessageId: 'shared-key',
    ));
    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $second,
        body: 'from-second',
        clientMessageId: 'shared-key',
    ));

    expect(Message::query()->count())->toBe(2)
        ->and(IdempotencyReceipt::query()->count())->toBe(2);
});

it('rolls the message and delivery intent back with the receipt, then accepts a retry', function (): void {
    DB::listen(static function (QueryExecuted $query): void {
        if (OutcomeFailureStage::$armed && preg_match('/^insert.*chatom_outbox/i', $query->sql) === 1) {
            throw new RuntimeException('forced-send-failure');
        }
    });
    ChatomConfig::override([]);
    OutcomeFailureStage::$armed = true;

    $sender = outcomeSender('736304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);
    $payload = new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'retry-after-rollback',
        clientMessageId: 'client-rollback',
    );

    expect(fn () => app(MessageService::class)->send($payload))->toThrow(RuntimeException::class, 'forced-send-failure');

    expect(Message::query()->count())->toBe(0)
        ->and(OutboxMessage::query()->count())->toBe(0)
        ->and(IdempotencyReceipt::query()->value('state'))->toBe('rolled_back')
        ->and(IdempotencyReceipt::query()->value('resource_id'))->toBeNull();

    OutcomeFailureStage::$armed = false;
    $message = app(MessageService::class)->send($payload);

    expect(Message::query()->count())->toBe(1)
        ->and((string) $message->getKey())->not->toBe('')
        ->and(OutboxMessage::query()->count())->toBe(1)
        ->and(IdempotencyReceipt::query()->count())->toBe(1)
        ->and(IdempotencyReceipt::query()->value('state'))->toBe('committed')
        ->and(IdempotencyReceipt::query()->value('resource_id'))->toBe((string) $message->getKey());
});

it('does not dispatch MessageSent again on replay', function (): void {
    Event::fake([MessageSent::class]);
    $sender = outcomeSender('836304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);
    $payload = new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'fact-once',
        clientMessageId: 'client-fact',
    );

    app(MessageService::class)->send($payload);
    app(MessageService::class)->send($payload);

    Event::assertDispatchedTimes(MessageSent::class, 1);
});

it('conflicts when the same key changes a meaning-bearing flag', function (): void {
    $sender = outcomeSender('a46304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);

    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'silent-intent',
        clientMessageId: 'client-silent',
    ));

    expect(fn () => app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'silent-intent',
        clientMessageId: 'client-silent',
        silent: true,
    )))->toThrow(ReceiptConflictException::class);

    expect(Message::query()->count())->toBe(1)
        ->and(IdempotencyReceipt::query()->count())->toBe(1);
});

it('keeps the same client key independent across channels', function (): void {
    $sender = outcomeSender('b46304e6-b54e-47f0-ba31-897fcb5d783a');
    $first = outcomeChannel($sender);
    $second = outcomeChannel($sender);

    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $first->getKey(),
        sender: $sender,
        body: 'channel-scope',
        clientMessageId: 'client-channel',
    ));
    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $second->getKey(),
        sender: $sender,
        body: 'channel-scope',
        clientMessageId: 'client-channel',
    ));

    expect(Message::query()->count())->toBe(2)
        ->and(IdempotencyReceipt::query()->count())->toBe(2);
});

it('persists one mention row when the same keyed send is retried', function (): void {
    $sender = outcomeSender('c46304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);
    $payload = new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => 'd46304e6-b54e-47f0-ba31-897fcb5d783a']],
        ]]]]),
        clientMessageId: 'client-mention',
    );

    app(MessageService::class)->send($payload);
    app(MessageService::class)->send($payload);

    expect(Message::query()->count())->toBe(1)
        ->and(Mention::query()->count())->toBe(1);
});

it('does not write a receipt when validation rejects the send', function (): void {
    $sender = outcomeSender('936304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);

    expect(fn () => app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        clientMessageId: 'client-empty',
    )))->toThrow(MessageRejectedException::class);

    expect(Message::query()->count())->toBe(0)
        ->and(IdempotencyReceipt::query()->count())->toBe(0);
});

function outcomeSender(string $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Outcome';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function outcomeChannel(Actor $sender): Channel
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
