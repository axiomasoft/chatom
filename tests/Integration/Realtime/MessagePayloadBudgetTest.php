<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Broadcasting\Internal\Services\PayloadBudget;
use Chatom\Broadcasting\Internal\Settings\BroadcastingSettings;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;
use Illuminate\Support\Facades\Log;

/**
 * Hybrid message delivery: message.created/updated carry the viewer-independent `content`
 * document under a byte budget; over budget the content is dropped first, then the body, with
 * `partial: true`. Required fields and per-viewer data never change.
 */
pest()->group('committed-baseline');

const MPB_SENDER = '5e1f0f4c-3f5e-4c1b-9b57-6f9d3c1f7a10';

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'mpb-spy');
});

function mpbSpy(): stdClass
{
    $spy = new stdClass;
    $spy->calls = [];

    DriverTesting::register(app(), 'broadcast', 'mpb-spy', static fn (): BroadcastDriver => new class($spy) implements BroadcastDriver
    {
        public function __construct(private readonly stdClass $spy) {}

        public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $this->spy->calls[] = ['event' => $event, 'payload' => $payload];
        }

        public function toUser(ActorRef $actor, string $event, array $payload): void {}

        public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
    });

    return $spy;
}

function mpbActor(): Actor
{
    return new class implements Actor
    {
        public function getChatomId(): string|int
        {
            return MPB_SENDER;
        }

        public function getChatomName(): string
        {
            return 'Sender';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function mpbChannel(): Channel
{
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => MPB_SENDER]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => MPB_SENDER,
        'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
    ]);

    return $channel;
}

function mpbSend(Channel $channel, string $text): Message
{
    return app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: mpbActor(),
        body: $text,
        content: MessageDocument::fromPlainText($text),
    ));
}

/** @return array<string, mixed> the data block of the last recorded event of that kind */
function mpbData(stdClass $spy, string $event): array
{
    $calls = array_values(array_filter($spy->calls, static fn (array $call): bool => $call['event'] === 'chatom.'.$event));
    expect($calls)->not->toBeEmpty();

    return $calls[array_key_last($calls)]['payload']['data'];
}

it('carries the canonical message-document on a small message.created', function (): void {
    $spy = mpbSpy();

    mpbSend(mpbChannel(), 'hello');

    $data = mpbData($spy, 'message.created');
    expect($data['content'])->toBeSameJson(MessageDocument::fromPlainText('hello')->toArray())
        ->and($data['body'])->toBe('hello')
        ->and($data)->not->toHaveKey('partial')
        ->and($data)->not->toHaveKey('viewer_state')
        ->and($data)->not->toHaveKey('nodes');
});

it('drops content first and flags partial when the envelope exceeds the budget', function (): void {
    $spy = mpbSpy();
    $channel = mpbChannel();
    $text = str_repeat('a', 1500);

    mpbSend($channel, $text);
    $full = $spy->calls[array_key_last($spy->calls)]['payload'];
    $withoutContent = $full;
    unset($withoutContent['data']['content']);
    ChatomConfig::set('chatom.broadcasting.max_payload_bytes', strlen((string) json_encode($withoutContent)) + 32);

    mpbSend($channel, $text);

    $data = mpbData($spy, 'message.created');
    expect($data)->not->toHaveKey('content')
        ->and($data['partial'])->toBeTrue()
        ->and($data['body'])->toBe($text)
        ->and($data['id'])->toBeString()
        ->and($data['sender'])->toBeArray();
});

it('drops the body too when it alone exceeds the budget and keeps required fields', function (): void {
    $spy = mpbSpy();
    ChatomConfig::set('chatom.broadcasting.max_payload_bytes', 1024);

    mpbSend(mpbChannel(), str_repeat('b', 4000));

    $payload = $spy->calls[array_key_last($spy->calls)]['payload'];
    $data = $payload['data'];
    expect($data)->not->toHaveKey('content')->not->toHaveKey('body')
        ->and($data['partial'])->toBeTrue()
        ->and(array_keys($data))->toContain('id', 'channel_id', 'sender', 'type')
        ->and(strlen((string) json_encode($payload)))->toBeLessThanOrEqual(1024);
});

it('applies the same budget to message.updated', function (): void {
    $spy = mpbSpy();
    $channel = mpbChannel();
    $message = mpbSend($channel, 'before');

    app(MessageService::class)->edit($message, EditMessageInput::forMessage($message, body: 'after'), mpbActor());
    $small = mpbData($spy, 'message.updated');
    expect($small['content'])->toBeSameJson(MessageDocument::fromPlainText('after')->toArray())->and($small)->not->toHaveKey('partial');

    ChatomConfig::set('chatom.broadcasting.max_payload_bytes', 1024);
    $message->refresh();
    app(MessageService::class)->edit($message, EditMessageInput::forMessage($message, body: str_repeat('c', 4000)), mpbActor());

    $big = mpbData($spy, 'message.updated');
    expect($big)->not->toHaveKey('content')->not->toHaveKey('body')->and($big['partial'])->toBeTrue()->and($big['id'])->toBe((string) $message->getKey());
});

it('publishes the minimal form and logs a diagnostic when even that exceeds the budget', function (): void {
    Log::spy();
    ChatomConfig::set('chatom.broadcasting.max_payload_bytes', 1024);
    $envelope = ['id' => 'x', 'type' => 'io.chatom.message.created', 'data' => ['id' => '1', 'channel_id' => str_repeat('z', 2000), 'content' => ['type' => 'doc'], 'body' => 'b']];

    $fitted = app(PayloadBudget::class)->fit($envelope);

    expect($fitted['data'])->not->toHaveKey('content')->not->toHaveKey('body')->and($fitted['data']['partial'])->toBeTrue();
    Log::shouldNotHaveReceived('warning');
    app(PayloadBudget::class)->report($fitted);
    Log::shouldHaveReceived('warning')->once();
});

it('rejects a budget below the 1024 byte floor', function (): void {
    try {
        expect(function (): void {
            ChatomConfig::set('chatom.broadcasting.max_payload_bytes', 512);
            app(BroadcastingSettings::class);
        })->toThrow('max_payload_bytes: must be between 1024 and 1048576');
    } finally {
        ChatomConfig::set('chatom.broadcasting.max_payload_bytes', 8192);
    }
});

it('keeps events without content or body untouched and only logs when over budget', function (): void {
    Log::spy();
    ChatomConfig::set('chatom.broadcasting.max_payload_bytes', 1024);
    $envelope = ['id' => 'x', 'data' => ['message_id' => '1', 'data' => str_repeat('d', 3000)]];

    expect(app(PayloadBudget::class)->fit($envelope))->toBe($envelope);
    Log::shouldNotHaveReceived('warning');
    app(PayloadBudget::class)->report($envelope);
    Log::shouldHaveReceived('warning')->once();
});

it('budgets the escaped JSON representation used by broadcasting transports', function (): void {
    $envelope = ['id' => 'unicode', 'data' => ['id' => '1', 'body' => str_repeat('я', 2000)]];

    $fitted = app(PayloadBudget::class)->fit($envelope);

    expect(strlen(json_encode($fitted, JSON_THROW_ON_ERROR)))->toBeLessThanOrEqual(8192)
        ->and($fitted['data']['partial'] ?? false)->toBeTrue();
});
