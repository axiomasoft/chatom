<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Channels\Models\Channel;
use Chatom\Documents\ChatomDocument;
use Chatom\Documents\Internal\Services\ExtensionActionService;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\SendMessageData;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Models\OperationReceipt;
use Chatom\Testkit\Fixtures\Extensions\CounterExtension;
use Chatom\Testkit\Fixtures\Extensions\CounterExtensionFixture;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('chatom.drivers.broadcast', 'null');
    CounterExtensionFixture::install();
});

afterEach(function (): void {
    CounterExtensionFixture::uninstall();
});

it('does not let the same client key collide across messages that share an instance id', function (): void {
    $sender = extensionActor('f46304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = extensionChannel($sender);
    $first = extensionMessage($channel, $sender, 'shared-instance');
    $second = extensionMessage($channel, $sender, 'shared-instance');
    $service = app(ExtensionActionService::class);

    $service->act(message: $first, instanceId: 'shared-instance', actionId: 'increment', value: null, actor: $sender, idempotencyKey: 'same-key', panel: 'default');
    $service->act(message: $second, instanceId: 'shared-instance', actionId: 'increment', value: null, actor: $sender, idempotencyKey: 'same-key', panel: 'default');

    expect(CounterExtension::query()->count())->toBe(2)
        ->and(OperationReceipt::query()->count())->toBe(2)
        ->and(CounterExtension::query()->where('message_id', $first->getKey())->firstOrFail()->getAttribute('data')['count'])->toBe(1)
        ->and(CounterExtension::query()->where('message_id', $second->getKey())->firstOrFail()->getAttribute('data')['count'])->toBe(1);
});

it('conflicts when the same message key changes the action value', function (): void {
    $sender = extensionActor('f56304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = extensionChannel($sender);
    $message = extensionMessage($channel, $sender, 'cnt-value');
    $service = app(ExtensionActionService::class);

    $service->act(message: $message, instanceId: 'cnt-value', actionId: 'increment', value: 'a', actor: $sender, idempotencyKey: 'value-key', panel: 'default');

    expect(fn () => $service->act(
        message: $message->fresh() ?? $message,
        instanceId: 'cnt-value',
        actionId: 'increment',
        value: 'b',
        actor: $sender,
        idempotencyKey: 'value-key',
        panel: 'default',
    ))->toThrow(ReceiptConflictException::class);

    expect(OperationReceipt::query()->count())->toBe(1);
});

it('writes no receipt when the action has no client key', function (): void {
    $sender = extensionActor('f66304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = extensionChannel($sender);
    $message = extensionMessage($channel, $sender, 'cnt-open');
    $service = app(ExtensionActionService::class);

    $service->act(message: $message, instanceId: 'cnt-open', actionId: 'increment', value: null, actor: $sender, idempotencyKey: null, panel: 'default');
    $service->act(message: $message->fresh() ?? $message, instanceId: 'cnt-open', actionId: 'increment', value: null, actor: $sender, idempotencyKey: null, panel: 'default');

    expect(OperationReceipt::query()->count())->toBe(0)
        ->and(CounterExtension::query()->where('instance_id', 'cnt-open')->firstOrFail()->getAttribute('data')['count'])->toBe(1);
});

function extensionActor(string $id): Chatable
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
            return 'Extension';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function extensionChannel(Chatable $sender): Channel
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

function extensionMessage(Channel $channel, Chatable $sender, string $instanceId): Message
{
    return app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: ChatomDocument::fromArray([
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
