<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Members\MemberRole;
use Chatom\Events\Messages\MessageSent;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Exceptions\Operations\ReceiptConflictException;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Mentions\Mention;
use Chatom\Models\Messages\Message;
use Chatom\Models\Operations\OperationReceipt;
use Chatom\Models\Webhooks\OutboxMessage;
use Chatom\Pipeline\SendContext;
use Chatom\Services\Messages\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('chatom.drivers.broadcast', 'null');
    OutcomeAfterCommitPipe::$scheduled = 0;
    OutcomeAfterCommitPipe::$ran = 0;
    OutcomeFailurePipe::$armed = false;
});

it('replays the same key and intent without a second message, child, or after-commit', function (): void {
    $pipes = config('chatom.pipeline.send_message');
    $pipes[] = OutcomeAfterCommitPipe::class;
    config()->set('chatom.pipeline.send_message', $pipes);

    $sender = outcomeSender('136304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);
    $payload = new SendMessageData(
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
        ->and(OperationReceipt::query()->count())->toBe(1)
        ->and(OperationReceipt::query()->value('state'))->toBe('committed')
        ->and(OperationReceipt::query()->value('outcome'))->toBe('created')
        ->and(OperationReceipt::query()->value('delivery_intent_id'))->toBe('message.created:'.$first->getKey())
        ->and(OutcomeAfterCommitPipe::$scheduled)->toBe(1)
        ->and(OutcomeAfterCommitPipe::$ran)->toBe(1);
});

it('conflicts when the same key carries a different body and writes nothing new', function (): void {
    $sender = outcomeSender('236304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);

    app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'original-intent',
        clientMessageId: 'client-conflict',
    ));

    expect(fn () => app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'different-intent',
        clientMessageId: 'client-conflict',
    )))->toThrow(ReceiptConflictException::class);

    expect(Message::query()->count())->toBe(1)
        ->and(Message::query()->value('body'))->toBe('original-intent')
        ->and(OutboxMessage::query()->count())->toBe(1)
        ->and(OperationReceipt::query()->count())->toBe(1);
});

it('creates two messages for different keys with the same body', function (): void {
    $sender = outcomeSender('336304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);

    app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'identical',
        clientMessageId: 'key-a',
    ));
    app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'identical',
        clientMessageId: 'key-b',
    ));

    expect(Message::query()->count())->toBe(2)
        ->and(OperationReceipt::query()->count())->toBe(2);
});

it('keeps sends without a client key as separate messages and writes no receipt', function (): void {
    $sender = outcomeSender('436304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);

    app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'unkeyed',
    ));
    app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'unkeyed',
    ));

    expect(Message::query()->count())->toBe(2)
        ->and(OperationReceipt::query()->count())->toBe(0);
});

it('does not let two actors share a client key in one channel', function (): void {
    $first = outcomeSender('536304e6-b54e-47f0-ba31-897fcb5d783a');
    $second = outcomeSender('636304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($first);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => $second->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $first,
        body: 'from-first',
        clientMessageId: 'shared-key',
    ));
    app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $second,
        body: 'from-second',
        clientMessageId: 'shared-key',
    ));

    expect(Message::query()->count())->toBe(2)
        ->and(OperationReceipt::query()->count())->toBe(2);
});

it('rolls the message and delivery intent back with the receipt, then accepts a retry', function (): void {
    $pipes = config('chatom.pipeline.send_message');
    $pipes[] = OutcomeFailurePipe::class;
    config()->set('chatom.pipeline.send_message', $pipes);
    OutcomeFailurePipe::$armed = true;

    $sender = outcomeSender('736304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);
    $payload = new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'retry-after-rollback',
        clientMessageId: 'client-rollback',
    );

    expect(fn () => app(MessageService::class)->send($payload))->toThrow(RuntimeException::class, 'forced-send-failure');

    expect(Message::query()->count())->toBe(0)
        ->and(OutboxMessage::query()->count())->toBe(0)
        ->and(OperationReceipt::query()->value('state'))->toBe('rolled_back')
        ->and(OperationReceipt::query()->value('resource_id'))->toBeNull();

    OutcomeFailurePipe::$armed = false;
    $message = app(MessageService::class)->send($payload);

    expect(Message::query()->count())->toBe(1)
        ->and((string) $message->getKey())->not->toBe('')
        ->and(OutboxMessage::query()->count())->toBe(1)
        ->and(OperationReceipt::query()->count())->toBe(1)
        ->and(OperationReceipt::query()->value('state'))->toBe('committed')
        ->and(OperationReceipt::query()->value('resource_id'))->toBe((string) $message->getKey());
});

it('does not dispatch MessageSent again on replay', function (): void {
    Event::fake([MessageSent::class]);
    $sender = outcomeSender('836304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);
    $payload = new SendMessageData(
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

    app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'silent-intent',
        clientMessageId: 'client-silent',
    ));

    expect(fn () => app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'silent-intent',
        clientMessageId: 'client-silent',
        silent: true,
    )))->toThrow(ReceiptConflictException::class);

    expect(Message::query()->count())->toBe(1)
        ->and(OperationReceipt::query()->count())->toBe(1);
});

it('keeps the same client key independent across channels', function (): void {
    $sender = outcomeSender('b46304e6-b54e-47f0-ba31-897fcb5d783a');
    $first = outcomeChannel($sender);
    $second = outcomeChannel($sender);

    app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $first->getKey(),
        sender: $sender,
        body: 'channel-scope',
        clientMessageId: 'client-channel',
    ));
    app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $second->getKey(),
        sender: $sender,
        body: 'channel-scope',
        clientMessageId: 'client-channel',
    ));

    expect(Message::query()->count())->toBe(2)
        ->and(OperationReceipt::query()->count())->toBe(2);
});

it('persists one mention row when the same keyed send is retried', function (): void {
    $sender = outcomeSender('c46304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);
    $payload = new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'hello @mentioned',
        clientMessageId: 'client-mention',
        mentions: ['d46304e6-b54e-47f0-ba31-897fcb5d783a'],
    );

    app(MessageService::class)->send($payload);
    app(MessageService::class)->send($payload);

    expect(Message::query()->count())->toBe(1)
        ->and(Mention::query()->count())->toBe(1);
});

it('does not write a receipt when validation rejects the send', function (): void {
    $sender = outcomeSender('936304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = outcomeChannel($sender);

    expect(fn () => app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        clientMessageId: 'client-empty',
    )))->toThrow(MessageRejectedException::class);

    expect(Message::query()->count())->toBe(0)
        ->and(OperationReceipt::query()->count())->toBe(0);
});

function outcomeSender(string $id): Chatable
{
    return new class($id) implements Chatable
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

function outcomeChannel(Chatable $sender): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by' => (string) $sender->getChatomId(),
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

final class OutcomeAfterCommitPipe implements MessagePipe
{
    public static int $scheduled = 0;

    public static int $ran = 0;

    public function __construct(private readonly SendContext $context) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        self::$scheduled++;
        DB::connection($this->context->operation->connection)->afterCommit(static function (): void {
            OutcomeAfterCommitPipe::$ran++;
        });

        return $next($data);
    }
}

final class OutcomeFailurePipe implements MessagePipe
{
    public static bool $armed = false;

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if (self::$armed) {
            throw new RuntimeException('forced-send-failure');
        }

        return $next($data);
    }
}
