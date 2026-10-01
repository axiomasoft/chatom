<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Events\ExtensionUpdated;
use Chatom\Documents\Internal\Services\ExtensionActionService;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Internal\Services\CounterExtension;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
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

    $service->act(message: $first, instanceId: 'shared-instance', actionId: 'increment', value: null, actor: $sender, idempotencyKey: 'same-key', space: 'default');
    $service->act(message: $second, instanceId: 'shared-instance', actionId: 'increment', value: null, actor: $sender, idempotencyKey: 'same-key', space: 'default');

    expect(CounterExtension::query()->count())->toBe(2)
        ->and(IdempotencyReceipt::query()->count())->toBe(2)
        ->and(IdempotencyReceipt::query()->pluck('actor_type')->unique()->values()->all())
        ->toBe([str_replace("\0", '\\0', $sender::class)])
        ->and(CounterExtension::query()->where('message_id', $first->getKey())->firstOrFail()->getAttribute('data')['count'])->toBe(1)
        ->and(CounterExtension::query()->where('message_id', $second->getKey())->firstOrFail()->getAttribute('data')['count'])->toBe(1);
});

it('conflicts when the same message key changes the action value', function (): void {
    $sender = extensionActor('f56304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = extensionChannel($sender);
    $message = extensionMessage($channel, $sender, 'cnt-value');
    $service = app(ExtensionActionService::class);

    $service->act(message: $message, instanceId: 'cnt-value', actionId: 'increment', value: 'a', actor: $sender, idempotencyKey: 'value-key', space: 'default');

    expect(fn () => $service->act(
        message: $message->fresh() ?? $message,
        instanceId: 'cnt-value',
        actionId: 'increment',
        value: 'b',
        actor: $sender,
        idempotencyKey: 'value-key',
        space: 'default',
    ))->toThrow(ReceiptConflictException::class);

    expect(IdempotencyReceipt::query()->count())->toBe(1);
});

it('writes no receipt when the action has no client key', function (): void {
    $sender = extensionActor('f66304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = extensionChannel($sender);
    $message = extensionMessage($channel, $sender, 'cnt-open');
    $service = app(ExtensionActionService::class);

    $service->act(message: $message, instanceId: 'cnt-open', actionId: 'increment', value: null, actor: $sender, idempotencyKey: null, space: 'default');
    $service->act(message: $message->fresh() ?? $message, instanceId: 'cnt-open', actionId: 'increment', value: null, actor: $sender, idempotencyKey: null, space: 'default');

    expect(IdempotencyReceipt::query()->count())->toBe(0)
        ->and(CounterExtension::query()->where('instance_id', 'cnt-open')->firstOrFail()->getAttribute('data')['count'])->toBe(1);
});

it('publishes a node action only after the outer transaction commits', function (): void {
    $sender = extensionActor('f76304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = extensionChannel($sender);
    $message = extensionMessage($channel, $sender, 'cnt-outer');
    $seen = [];
    $baseline = DB::connection()->transactionLevel();
    Event::listen(ExtensionUpdated::class, static function ($event) use (&$seen, $baseline): void {
        expect(DB::connection()->transactionLevel())->toBe($baseline);
        $seen[] = $event->data['count'];
    });
    app(SpaceTransactions::class)->run(SpaceId::from('default'), function () use ($message, $sender, &$seen): void {
        app(ExtensionActionService::class)->act($message, 'cnt-outer', 'increment', null, $sender, 'outer-key');
        expect($seen)->toBe([]);
    });
    expect($seen)->toBe([1]);
});

it('discards node state, receipt, outbox and event when an outer transaction rolls back', function (): void {
    $sender = extensionActor('f86304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = extensionChannel($sender);
    $message = extensionMessage($channel, $sender, 'cnt-rollback');
    $seen = 0;
    Event::listen(ExtensionUpdated::class, static function () use (&$seen): void {
        $seen++;
    });
    $outboxBefore = DB::table('chatom_outbox')->count();
    expect(fn () => app(SpaceTransactions::class)->run(SpaceId::from('default'), function () use ($message, $sender, &$seen): void {
        app(ExtensionActionService::class)->act($message, 'cnt-rollback', 'increment', null, $sender, 'rollback-key');
        expect($seen)->toBe(0);

        throw new RuntimeException('abort outer transaction');
    }))->toThrow(RuntimeException::class, 'abort outer transaction');
    expect($seen)->toBe(0)
        ->and(CounterExtension::query()->where('instance_id', 'cnt-rollback')->firstOrFail()->getAttribute('data')['count'])->toBe(0)
        ->and(IdempotencyReceipt::query()->count())->toBe(0)
        ->and(DB::table('chatom_outbox')->count())->toBe($outboxBefore);
});

function extensionActor(string $id): Actor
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
            return 'Extension';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function extensionChannel(Actor $sender): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
    ]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_type' => 'user', 'user_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

function extensionMessage(Channel $channel, Actor $sender, string $instanceId): Message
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
