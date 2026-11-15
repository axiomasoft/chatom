<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Exceptions\ExtensionInstanceNotFoundException;
use Chatom\Documents\Internal\Services\ExtensionActionService;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Testkit\Internal\Services\CounterExtension;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    CounterExtensionFixture::install();
});

afterEach(function (): void {
    CounterExtensionFixture::uninstall();
});

it('returns the same message when the sender may still see it', function (): void {
    $sender = operationReplayActor('a16304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = operationReplayChannel($sender);
    $payload = operationReplaySend($channel, $sender, 'visible-body', 'replay-visible');

    $first = app(MessageService::class)->send($payload);
    $second = app(MessageService::class)->send($payload);

    expect((string) $second->getKey())->toBe((string) $first->getKey())
        ->and($second->body)->toBe('visible-body')
        ->and(Message::query()->count())->toBe(1)
        ->and(IdempotencyReceipt::query()->count())->toBe(1);
});

it('does not return the body after membership is revoked and does not write again', function (): void {
    $sender = operationReplayActor('a26304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = operationReplayChannel($sender);
    $payload = operationReplaySend($channel, $sender, 'secret-body', 'replay-revoked');
    $first = app(MessageService::class)->send($payload);

    ChannelMember::query()->where('actor_id', $sender->getChatomId())->update(['left_at' => now()]);

    try {
        app(MessageService::class)->send($payload);
        expect(false)->toBeTrue();
    } catch (NotAMemberException $exception) {
        expect($exception->getMessage())->not->toContain('secret-body');
    }

    expect(Message::query()->count())->toBe(1)
        ->and(Message::query()->value('body'))->toBe('secret-body')
        ->and((string) Message::query()->value('id'))->toBe((string) $first->getKey())
        ->and(IdempotencyReceipt::query()->count())->toBe(1);
});

it('does not disclose a soft-deleted message and does not restore it', function (): void {
    $sender = operationReplayActor('a36304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = operationReplayChannel($sender);
    $payload = operationReplaySend($channel, $sender, 'soft-body', 'replay-soft');
    $first = app(MessageService::class)->send($payload);

    $first->delete();

    $replay = app(MessageService::class)->send($payload);

    expect((string) $replay->getKey())->toBe((string) $first->getKey())
        ->and($replay->body)->toBeNull()
        ->and($replay->content)->toBeNull()
        ->and(Message::withTrashed()->whereKey($first->getKey())->value('body'))->toBe('soft-body')
        ->and(Message::query()->count())->toBe(0)
        ->and(IdempotencyReceipt::query()->count())->toBe(1);
});

it('replays a hidden or pending message content-free and as sent, like the original answer', function (MessageStatus $status): void {
    $sender = operationReplayActor('a66304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = operationReplayChannel($sender);
    $payload = operationReplaySend($channel, $sender, 'withheld-body', 'replay-'.$status->value);
    $first = app(MessageService::class)->send($payload);

    Message::query()->whereKey($first->getKey())->update(['status' => $status]);

    $replay = app(MessageService::class)->send($payload);

    expect((string) $replay->getKey())->toBe((string) $first->getKey())
        ->and($replay->body)->toBeNull()
        ->and($replay->content)->toBeNull()
        ->and($replay->extra_data)->toBeNull()
        ->and($replay->status)->toBe(MessageStatus::Sent)
        ->and(Message::query()->whereKey($first->getKey())->value('body'))->toBe('withheld-body')
        ->and(Message::query()->whereKey($first->getKey())->value('status'))->toBe($status)
        ->and(IdempotencyReceipt::query()->count())->toBe(1);
})->with([MessageStatus::Hidden, MessageStatus::Pending]);

it('withholds the body after delete-for-self and delete-for-everyone', function (DeleteScope $scope): void {
    $sender = operationReplayActor($scope === DeleteScope::SelfOnly
        ? 'a46304e6-b54e-47f0-ba31-897fcb5d783a'
        : 'a56304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = operationReplayChannel($sender);
    $payload = operationReplaySend($channel, $sender, 'deleted-body', 'replay-'.$scope->value);
    $first = app(MessageService::class)->send($payload);

    app(MessageService::class)->delete($first, $sender, $scope, (int) $first->revision);

    $replay = app(MessageService::class)->send($payload);
    $stored = Message::withTrashed()->whereKey($first->getKey())->first();

    expect((string) $replay->getKey())->toBe((string) $first->getKey())
        ->and($replay->body)->toBeNull()
        ->and($replay->content)->toBeNull()
        ->and($stored)->not->toBeNull()
        ->and($stored->body)->toBe($scope === DeleteScope::SelfOnly ? 'deleted-body' : null)
        ->and($stored->deleted_at === null)->toBe($scope === DeleteScope::SelfOnly)
        ->and(IdempotencyReceipt::query()->value('retention'))->toBe($scope === DeleteScope::SelfOnly ? 'active' : 'resource_deleted')
        ->and(Message::withTrashed()->count())->toBe(1);
})->with([
    DeleteScope::SelfOnly,
    DeleteScope::Everyone,
]);

it('answers not_found after purge and does not create another message', function (): void {
    $sender = operationReplayActor('a66304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = operationReplayChannel($sender);
    $payload = operationReplaySend($channel, $sender, 'purged-body', 'replay-purge');
    $first = app(MessageService::class)->send($payload);

    app(MessageService::class)->purge($first);

    try {
        app(MessageService::class)->send($payload);
        expect(false)->toBeTrue();
    } catch (MessageNotFoundException $exception) {
        expect($exception->getMessage())->not->toContain('purged-body');
    }

    expect(Message::withTrashed()->count())->toBe(0)
        ->and(IdempotencyReceipt::query()->count())->toBe(1)
        ->and(IdempotencyReceipt::query()->value('retention'))->toBe('resource_purged')
        ->and(IdempotencyReceipt::query()->value('state'))->toBe('committed');
});

it('does not return another actor\'s message for the same client key', function (): void {
    $sender = operationReplayActor('a76304e6-b54e-47f0-ba31-897fcb5d783a');
    $other = operationReplayActor('a86304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = operationReplayChannel($sender);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $other->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $first = app(MessageService::class)->send(operationReplaySend($channel, $sender, 'actor-a', 'shared-client'));
    $second = app(MessageService::class)->send(operationReplaySend($channel, $other, 'actor-b', 'shared-client'));

    expect((string) $second->getKey())->not->toBe((string) $first->getKey())
        ->and($second->body)->toBe('actor-b')
        ->and(Message::query()->count())->toBe(2)
        ->and(IdempotencyReceipt::query()->count())->toBe(2);
});

it('does not project an action after the actor loses membership', function (): void {
    $sender = operationReplayActor('a96304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = operationReplayChannel($sender);
    $message = replayExtensionMessage($channel, $sender, 'cnt-revoke');
    $service = app(ExtensionActionService::class);

    $service->act(
        message: $message,
        instanceId: 'cnt-revoke',
        actionId: 'increment',
        value: null,
        actor: $sender,
        idempotencyKey: 'ext-revoke',
        space: 'default',
    );

    ChannelMember::query()->where('actor_id', $sender->getChatomId())->update(['left_at' => now()]);

    expect(fn () => $service->act(
        message: $message,
        instanceId: 'cnt-revoke',
        actionId: 'increment',
        value: null,
        actor: $sender,
        idempotencyKey: 'ext-revoke',
        space: 'default',
    ))->toThrow(ActionNotAllowedException::class);

    expect(CounterExtension::query()->where('instance_id', 'cnt-revoke')->firstOrFail()->getAttribute('data')['count'])->toBe(1)
        ->and(IdempotencyReceipt::query()->count())->toBe(1);
});

it('does not project an action after the message is deleted', function (): void {
    $sender = operationReplayActor('aa6304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = operationReplayChannel($sender);
    $message = replayExtensionMessage($channel, $sender, 'cnt-deleted');
    $service = app(ExtensionActionService::class);

    $service->act(
        message: $message,
        instanceId: 'cnt-deleted',
        actionId: 'increment',
        value: null,
        actor: $sender,
        idempotencyKey: 'ext-deleted',
        space: 'default',
    );

    app(MessageService::class)->delete($message, $sender, DeleteScope::Everyone, (int) $message->revision);

    expect(fn () => $service->act(
        message: $message,
        instanceId: 'cnt-deleted',
        actionId: 'increment',
        value: null,
        actor: $sender,
        idempotencyKey: 'ext-deleted',
        space: 'default',
    ))->toThrow(ExtensionInstanceNotFoundException::class);

    expect(CounterExtension::query()->where('instance_id', 'cnt-deleted')->firstOrFail()->getAttribute('data')['count'])->toBe(1);
});

function operationReplayActor(string $id): Actor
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
            return 'Replay';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function operationReplayChannel(Actor $sender): Channel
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

function operationReplaySend(Channel $channel, Actor $sender, string $body, string $key): SendMessageInput
{
    return new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: $body,
        clientMessageId: $key,
    );
}

function replayExtensionMessage(Channel $channel, Actor $sender, string $instanceId): Message
{
    return app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: MessageDocument::fromArray([
            'type' => 'doc',
            'content' => [[
                'type' => 'extension',
                'attrs' => [
                    'ext' => CounterExtensionFixture::SLUG,
                    'instanceId' => $instanceId,
                    'version' => 1,
                    'fallbackText' => '[counter]',
                    'data' => ['label' => 'Votes', 'count' => 0],
                ],
            ]],
        ]),
    ));
}
