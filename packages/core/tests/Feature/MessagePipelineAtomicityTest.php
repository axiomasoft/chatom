<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Testkit\PipelineTesting;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    AtomicityFailureStage::$armed = false;
});

it('rolls back the message and delivery intent when a later pipe fails, then accepts the same intent', function (): void {
    DB::listen(static function (QueryExecuted $query): void {
        if (AtomicityFailureStage::$armed && preg_match('/^insert.*chatom_outbox/i', $query->sql) === 1) {
            throw new RuntimeException('forced-send-failure');
        }
    });
    ChatomConfig::override([]);
    AtomicityFailureStage::$armed = true;

    $sender = atomicitySender('a36304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = atomicityChannel($sender);
    $payload = new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'atomic-retry',
        clientMessageId: 'client-atomic',
    );

    expect(fn () => app(MessageService::class)->send($payload))->toThrow(RuntimeException::class, 'forced-send-failure');

    expect(Message::query()->count())->toBe(0)
        ->and(OutboxMessage::query()->count())->toBe(0)
        ->and(IdempotencyReceipt::query()->value('state'))->toBe('rolled_back');

    AtomicityFailureStage::$armed = false;
    $message = app(MessageService::class)->send($payload);

    expect(Message::query()->count())->toBe(1)
        ->and(OutboxMessage::query()->count())->toBe(1)
        ->and(IdempotencyReceipt::query()->count())->toBe(1)
        ->and(IdempotencyReceipt::query()->value('state'))->toBe('committed')
        ->and(IdempotencyReceipt::query()->value('resource_id'))->toBe((string) $message->getKey());
});

it('does not keep a receipt when authorization fails before the claim', function (): void {
    $sender = atomicitySender('b36304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
    ]);

    expect(fn () => app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'not-a-member',
        clientMessageId: 'client-nonmember',
    )))->toThrow(NotAMemberException::class);

    expect(Message::query()->count())->toBe(0)
        ->and(IdempotencyReceipt::query()->count())->toBe(0);
});

it('rechecks membership after the channel lock before persisting a send', function (): void {
    PipelineTesting::stage(app(), StageDefinition::make('test.remove-preflight')->for('message.send')->in(Phase::Validate)->handledBy(RemoveSenderAfterPreflightStage::class));
    ChatomConfig::override([]);

    $sender = atomicitySender('b36304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = atomicityChannel($sender);

    expect(fn () => app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'too late',
        clientMessageId: 'client-removed',
    )))->toThrow(NotAMemberException::class);

    expect(Message::query()->count())->toBe(0)
        ->and(IdempotencyReceipt::query()->count())->toBe(0);
});

function atomicitySender(string $id): Actor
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
            return 'Atomicity';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function atomicityChannel(Actor $sender): Channel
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
