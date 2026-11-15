<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Internal\Contracts\MentionRepository;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Proves the send pipeline PERSISTS parsed mentions: ParseMentions
 * fills $data->mentions from the document's `mention` NODES, PersistMentions
 * then writes one mention row per target — synchronously inside the send
 * transaction, right after PersistMessage. Without this pipe the mentions-inbox
 * (GET /mentions) would always be empty in production. Drives
 * MessageService::send end-to-end against the default-space SQLite schema with
 * Null drivers.
 *
 * Mentions come from structured
 * `mention` nodes ({type:'mention', attrs:{userId}}) in the canonical content
 * document, NOT a regex over the plaintext. A doc with mention nodes for alice
 * and bob yields mentions ['6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', '9f9d51bc-70ef-21ca-5c14-f307980a29d8'] and the rows carry those as actor_id.
 * Mentions passed on the command are replaced: the document is the only source.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

/**
 * Minimal Actor test double — the send pipeline takes a member object,
 * not an id.
 */
function persistMentionsSender(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a'): Actor
{
    return new class($id) implements Actor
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
function persistMentionsChannel(Actor $sender): Channel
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

function persistMentionsService(): MessageService
{
    return app(MessageService::class);
}

/**
 * A single-paragraph document mixing plain text with `mention` nodes for the
 * given target ids — the structured source of mention rows.
 *
 * @param  array<int, string>  $userIds
 */
function persistMentionsDocument(array $userIds): MessageDocument
{
    $inline = [['type' => 'text', 'text' => 'ping ']];

    foreach ($userIds as $userId) {
        $inline[] = ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => $userId]];
        $inline[] = ['type' => 'text', 'text' => ' '];
    }

    return MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => $inline],
        ],
    ]);
}

// ---------------------------------------------------------------------------
// happy path — mention NODES in the message-document become mention rows
// ---------------------------------------------------------------------------

it('persists a mention row per mention node when a message is sent', function (): void {
    $sender = persistMentionsSender();
    $channel = persistMentionsChannel($sender);

    $message = persistMentionsService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: persistMentionsDocument(['6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', '9f9d51bc-70ef-21ca-5c14-f307980a29d8']),
    ));

    $rows = Mention::query()->where('message_id', $message->getKey())->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('actor_id')->map('strval')->sort()->values()->all())->toBe(['6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', '9f9d51bc-70ef-21ca-5c14-f307980a29d8'])
        // every row points at the just-sent message
        ->and($rows->pluck('message_id')->unique()->all())->toBe([$message->getKey()]);
});

it('does not extract mentions from a plain @-string when no document carries mention nodes', function (): void {
    $sender = persistMentionsSender();
    $channel = persistMentionsChannel($sender);

    // A plain-string send is wrapped into a single-paragraph TEXT-only document;
    // it carries no mention nodes, so no mention rows are written (the regex
    // fallback only fires when content is genuinely absent — never here).
    $message = persistMentionsService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'ping @alice and @bob please',
    ));

    expect(Mention::query()->where('message_id', $message->getKey())->exists())->toBeFalse();
});

it('ignores mentions passed on the command: only mention nodes count', function (): void {
    $sender = persistMentionsSender();
    $channel = persistMentionsChannel($sender);

    $message = persistMentionsService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'no mention nodes here',
        content: MessageDocument::fromPlainText('no mention nodes here'),
        mentions: [ActorRef::of('user', 'a9a01980-10a6-073d-b964-34f6cc5f22a8')],
    ));

    expect(Mention::query()->where('message_id', $message->getKey())->exists())->toBeFalse();
});

it('persists one row per mention node with the actor type it names', function (): void {
    $sender = persistMentionsSender();
    $channel = persistMentionsChannel($sender);

    $message = persistMentionsService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => 'a9a01980-10a6-073d-b964-34f6cc5f22a8']],
            ['type' => 'mention', 'attrs' => ['actorId' => '16108387-43cc-90e3-e4fd-da748282d9b8', 'actorType' => 'user']],
        ]]]]),
    ));

    $userIds = Mention::query()
        ->where('message_id', $message->getKey())
        ->pluck('actor_id')
        ->map('strval')
        ->sort()
        ->values()
        ->all();

    expect($userIds)->toBe(['16108387-43cc-90e3-e4fd-da748282d9b8', 'a9a01980-10a6-073d-b964-34f6cc5f22a8'])
        ->and(Mention::query()->where('message_id', $message->getKey())->pluck('actor_type')->unique()->all())->toBe([ActorRef::USER]);
});

it('rejects a mention node whose actor type no provider owns', function (string $type, string $reason): void {
    $sender = persistMentionsSender();
    $channel = persistMentionsChannel($sender);

    expect(fn () => persistMentionsService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'mention', 'attrs' => ['actorId' => '42', 'actorType' => $type]],
        ]]]]),
    )))->toThrow(MessageRejectedException::class, $reason)
        ->and(Message::query()->count())->toBe(0);
})->with([
    'unregistered type' => ['robot', 'robot'],
    'malformed type' => ['Not A Type', 'attrs.actorType'],
]);

// ---------------------------------------------------------------------------
// no mentions — no rows
// ---------------------------------------------------------------------------

it('writes no mention rows when the message mentions nobody', function (): void {
    $sender = persistMentionsSender();
    $channel = persistMentionsChannel($sender);

    $message = persistMentionsService()->send(new SendMessageInput(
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
        'body' => '',
        'content' => persistMentionsDocument(['6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', '9f9d51bc-70ef-21ca-5c14-f307980a29d8']),
        'clientMessageId' => 'cmid-mentions-1',
    ];

    $first = persistMentionsService()->send(new SendMessageInput(...$payload));
    $second = persistMentionsService()->send(new SendMessageInput(...$payload));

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
    // The inbox lists mentions in channels where the mentioned actor holds an active seat.
    ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', 'channel_role' => MemberRole::Member, 'joined_at' => now()]);

    $message = persistMentionsService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: persistMentionsDocument(['6384e2b2-184b-cbf5-8ecc-f10ca7a6563c']),
    ));

    $inbox = app(MentionRepository::class)->forUser(userId: ActorRef::of('user', '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'));

    expect($inbox->pluck('message_id')->map('strval')->all())->toBe([(string) $message->getKey()])
        ->and($inbox->first()->relationLoaded('message'))->toBeTrue()
        ->and((string) $inbox->first()->message->getKey())->toBe((string) $message->getKey());
});
