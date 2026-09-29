<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Diagnostics\Internal\Services\ReceiptDiagnostics;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

it('keeps in-flight and committed receipts when prune runs twice', function (): void {
    $sender = retentionActor('b16304e6-b54e-47f0-ba31-897fcb5d783a');
    $channel = retentionChannel($sender);
    $payload = new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'kept-body',
        clientMessageId: 'retention-key',
    );

    $message = app(MessageService::class)->send($payload);

    IdempotencyReceipt::query()->insert([
        'space' => 'default',
        'actor_namespace' => 'user',
        'actor_id' => 'inflight-actor',
        'operation' => 'message.send',
        'target_key' => 'channel:inflight',
        'client_key' => 'inflight-key',
        'fingerprint_version' => 1,
        'fingerprint' => str_repeat('ab', 32),
        'state' => 'in_flight',
        'outcome' => null,
        'resource_type' => null,
        'resource_id' => null,
        'delivery_intent_id' => null,
        'retention' => 'active',
        'attempt' => 1,
        'created_at' => now()->subDays(90),
        'updated_at' => now()->subDays(90),
    ]);

    IdempotencyReceipt::query()->where('client_key', 'retention-key')->update([
        'created_at' => now()->subDays(90),
        'updated_at' => now()->subDays(90),
    ]);

    ChatomConfig::set('chatom.idempotency.ttl', 1);

    $this->artisan('chatom:prune', ['--days' => 0])->assertSuccessful();
    $this->artisan('chatom:prune', ['--days' => 0])->assertSuccessful();

    expect(IdempotencyReceipt::query()->count())->toBe(2)
        ->and(IdempotencyReceipt::query()->where('state', 'in_flight')->count())->toBe(1)
        ->and(IdempotencyReceipt::query()->where('client_key', 'retention-key')->value('state'))->toBe('committed');

    $replay = app(MessageService::class)->send($payload);

    expect((string) $replay->getKey())->toBe((string) $message->getKey())
        ->and(Message::query()->count())->toBe(1)
        ->and($replay->body)->toBe('kept-body');
});

it('does not put client keys, actor ids or fingerprints on receipt diagnostics', function (): void {
    $secretKey = 'client-key-secret-xyz';
    $secretActor = 'actor-secret-xyz';
    $secretDigest = str_repeat('cd', 32);

    $labels = ReceiptDiagnostics::labels($secretKey, $secretActor);
    $described = json_encode(ReceiptDiagnostics::describe());

    expect(json_encode($labels))->not->toContain($secretKey)
        ->and(json_encode($labels))->not->toContain($secretActor)
        ->and($described)->not->toContain($secretDigest)
        ->and(ReceiptDiagnostics::describe()['retention_horizon'])->toBe('none')
        ->and($labels['operation'])->toBe('other')
        ->and($labels['outcome'])->toBeNull();
});

function retentionActor(string $id): Actor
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
            return 'Retention';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function retentionChannel(Actor $sender): Channel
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
