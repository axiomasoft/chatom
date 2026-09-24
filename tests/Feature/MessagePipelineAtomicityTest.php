<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Members\MemberRole;
use Chatom\Exceptions\NotAMemberException;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Models\Operations\OperationReceipt;
use Chatom\Models\Webhooks\OutboxMessage;
use Chatom\Pipeline\Pipes\AuthorizeSender;
use Chatom\Services\Messages\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('chatom.drivers.broadcast', 'null');
    AtomicityFailurePipe::$armed = false;
});

it('rolls back the message and delivery intent when a later pipe fails, then accepts the same intent', function (): void {
    $pipes = config('chatom.pipeline.send_message');
    $pipes[] = AtomicityFailurePipe::class;
    config()->set('chatom.pipeline.send_message', $pipes);
    AtomicityFailurePipe::$armed = true;

    $sender = atomicitySender('a36304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = atomicityChannel($sender);
    $payload = new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'atomic-retry',
        clientMessageId: 'client-atomic',
    );

    expect(fn () => app(MessageService::class)->send($payload))->toThrow(RuntimeException::class, 'forced-send-failure');

    expect(Message::query()->count())->toBe(0)
        ->and(OutboxMessage::query()->count())->toBe(0)
        ->and(OperationReceipt::query()->value('state'))->toBe('rolled_back');

    AtomicityFailurePipe::$armed = false;
    $message = app(MessageService::class)->send($payload);

    expect(Message::query()->count())->toBe(1)
        ->and(OutboxMessage::query()->count())->toBe(1)
        ->and(OperationReceipt::query()->count())->toBe(1)
        ->and(OperationReceipt::query()->value('state'))->toBe('committed')
        ->and(OperationReceipt::query()->value('resource_id'))->toBe((string) $message->getKey());
});

it('does not keep a receipt when authorization fails before the claim', function (): void {
    $sender = atomicitySender('b36304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by' => (string) $sender->getChatomId(),
    ]);

    expect(fn () => app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'not-a-member',
        clientMessageId: 'client-nonmember',
    )))->toThrow(NotAMemberException::class);

    expect(Message::query()->count())->toBe(0)
        ->and(OperationReceipt::query()->count())->toBe(0);
});

it('rechecks membership after the channel lock before persisting a send', function (): void {
    $pipes = config('chatom.pipeline.send_message');
    array_splice($pipes, array_search(AuthorizeSender::class, $pipes, true) + 1, 0, [RemoveSenderAfterPreflightPipe::class]);
    config()->set('chatom.pipeline.send_message', $pipes);

    $sender = atomicitySender('b36304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = atomicityChannel($sender);

    expect(fn () => app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'too late',
        clientMessageId: 'client-removed',
    )))->toThrow(NotAMemberException::class);

    expect(Message::query()->count())->toBe(0)
        ->and(OperationReceipt::query()->value('state'))->toBe('rolled_back');
});

function atomicitySender(string $id): Chatable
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
            return 'Atomicity';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function atomicityChannel(Chatable $sender): Channel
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

final class AtomicityFailurePipe implements MessagePipe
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

final class RemoveSenderAfterPreflightPipe implements MessagePipe
{
    public function handle(SendMessageData $data, Closure $next): mixed
    {
        ChannelMember::query()
            ->where('channel_id', $data->channelId)
            ->where('user_id', $data->sender->getChatomId())
            ->update(['left_at' => now()]);

        return $next($data);
    }
}
