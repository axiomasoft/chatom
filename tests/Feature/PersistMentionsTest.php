<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Contracts\Mentions\MentionRepository;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Members\MemberRole;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Mentions\Mention;
use Chatom\Models\Messages\Message;
use Chatom\Services\Messages\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Proves the send pipeline PERSISTS parsed mentions (Unit F2): ParseMentions
 * fills $data->mentions from the body, PersistMentions then writes one mention
 * row per target — synchronously inside the send transaction, right after
 * PersistMessage. Without this pipe the mentions-inbox (GET /mentions) would
 * always be empty in production. Drives MessageService::send end-to-end against
 * the default-panel SQLite schema with Null drivers.
 *
 * The targets are headless ids (a token IS the mentioned id): the body
 * '@alice @bob' yields mentions ['alice', 'bob'] and the rows carry those as
 * user_id.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('chatom.drivers.broadcast', 'null');
});

/**
 * Minimal Chatable test double — the send pipeline takes a participant object,
 * not an id.
 */
function persistMentionsSender(string|int $id = 'sender-1'): Chatable
{
    return new class($id) implements Chatable
    {
        public function __construct(
            private readonly string|int $id,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Sender '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * A persisted channel plus an active membership for the sender, so AuthorizeSender
 * lets the send through.
 */
function persistMentionsChannel(Chatable $sender): Channel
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

function persistMentionsService(): MessageService
{
    return app(MessageService::class);
}

// ---------------------------------------------------------------------------
// happy path — @-mentions in the body become mention rows for the message
// ---------------------------------------------------------------------------

it('persists a mention row per parsed @-target when a message is sent', function (): void {
    $sender = persistMentionsSender();
    $channel = persistMentionsChannel($sender);

    $message = persistMentionsService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'ping @alice and @bob please',
    ));

    $rows = Mention::query()->where('message_id', $message->getKey())->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('user_id')->map('strval')->sort()->values()->all())->toBe(['alice', 'bob'])
        // every row points at the just-sent message
        ->and($rows->pluck('message_id')->unique()->all())->toBe([$message->getKey()]);
});

it('persists mentions supplied explicitly on the command', function (): void {
    $sender = persistMentionsSender();
    $channel = persistMentionsChannel($sender);

    $message = persistMentionsService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'no inline tokens here',
        mentions: ['carol', 'dave'],
    ));

    $userIds = Mention::query()
        ->where('message_id', $message->getKey())
        ->pluck('user_id')
        ->map('strval')
        ->sort()
        ->values()
        ->all();

    expect($userIds)->toBe(['carol', 'dave']);
});

// ---------------------------------------------------------------------------
// no mentions — no rows
// ---------------------------------------------------------------------------

it('writes no mention rows when the message mentions nobody', function (): void {
    $sender = persistMentionsSender();
    $channel = persistMentionsChannel($sender);

    $message = persistMentionsService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'a plain message with no targets',
    ));

    expect(Mention::query()->where('message_id', $message->getKey())->exists())->toBeFalse()
        ->and(Mention::query()->count())->toBe(0);
});

// ---------------------------------------------------------------------------
// idempotency — an idempotent resend does not duplicate mention rows
// ---------------------------------------------------------------------------

it('does not duplicate mention rows for an idempotent resend', function (): void {
    $sender = persistMentionsSender();
    $channel = persistMentionsChannel($sender);

    $payload = [
        'channelId' => (string) $channel->getKey(),
        'sender' => $sender,
        'body' => 'retry @alice @bob',
        'clientMessageId' => 'cmid-mentions-1',
    ];

    $first = persistMentionsService()->send(new SendMessageData(...$payload));
    $second = persistMentionsService()->send(new SendMessageData(...$payload));

    // Same message (idempotent), and exactly two mention rows total — not four.
    expect($second->getKey())->toBe($first->getKey())
        ->and(Mention::query()->where('message_id', $first->getKey())->count())->toBe(2)
        ->and(Mention::query()->count())->toBe(2);
});

// ---------------------------------------------------------------------------
// end-to-end — a persisted mention surfaces in the actor's inbox
// ---------------------------------------------------------------------------

it('surfaces a persisted mention in the mentioned actor inbox read', function (): void {
    $sender = persistMentionsSender();
    $channel = persistMentionsChannel($sender);

    $message = persistMentionsService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'heads up @alice',
    ));

    $inbox = app(MentionRepository::class)->forUser(userId: 'alice');

    expect($inbox->pluck('message_id')->map('strval')->all())->toBe([(string) $message->getKey()])
        ->and($inbox->first()->relationLoaded('message'))->toBeTrue()
        ->and((string) $inbox->first()->message->getKey())->toBe((string) $message->getKey());
});
