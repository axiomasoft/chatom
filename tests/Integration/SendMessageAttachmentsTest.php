<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Internal\Persistence\EloquentAttachmentStoreRepository;
use Chatom\Attachments\Models\Attachment;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\VoiceMessage\Testing\FakeMediaProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Drives end-to-end (CORE persist & expose message attachments at
 * send). Sends carrying attachments[] persist one Attachment row per AttachmentData
 * INSIDE the send transaction (PersistAttachments runs after PersistMessage, before
 * the side-effect pipes), and a read-back — send response or history — exposes the
 * rows through MessageResource's attachments[] identically. The point: a chatom.voice-message / chatom.image node's attachmentIndex resolves to the
 * persisted attachment, so the read-back carries the server-probed meta.duration_ms.
 *
 * Runs on the default-space SQLite schema with the Null broadcast driver, exactly
 * like SendContentDocumentTest / SendExtensionContentTest. The harness binds
 * FakeMediaProbe (canned duration_ms 18342) app-wide.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : attachSender($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return attachSender($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
});

/**
 * Minimal Actor test double — the send pipeline takes a member object.
 */
function attachSender(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a'): Actor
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
function attachChannel(Actor $sender): Channel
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

function attachService(): MessageService
{
    return app(MessageService::class);
}

/** Seed a server-owned validated upload; this suite exercises send/read, not storage. */
function attachStaged(AttachmentData $data, Actor $sender, Channel $channel): AttachmentData
{
    $identity = app(ActorDirectory::class)->refOf($sender);
    $row = Attachment::query()->create([
        'message_id' => null,
        'channel_id' => (string) $channel->getKey(),
        'actor_type' => $identity->type,
        'actor_id' => $identity->id,
        'state' => MediaState::Validated,
        'storage_key' => $data->url,
        'url' => 'staging',
        'type' => $data->type,
        'size_bytes' => $data->sizeBytes,
        'name' => $data->name,
        'meta' => $data->meta === [] ? null : $data->meta,
    ]);

    $row->url = (string) $row->getKey();
    $row->save();

    return new AttachmentData(
        type: $data->type,
        url: (string) $row->getKey(),
        sizeBytes: $data->sizeBytes,
        name: $data->name,
        meta: $data->meta,
    );
}

/**
 * The MessageResource payload for a freshly re-read message, exercising the SAME
 * whenLoaded('attachments') path a history read-back uses.
 *
 * @return array<string, mixed>
 */
function attachReadBack(Message $message): array
{
    $fresh = $message->fresh();

    // Resolve through the resource's JSON response so nested resource collections
    // (attachments[], nodes[]) are fully materialised into arrays — a raw
    // toArray() leaves them as unresolved JsonResource objects.
    /** @var array<string, mixed> $data */
    $data = MessageResource::make(app(MessageViewMapper::class)->map($fresh, app(ScopeResolver::class)->spaceFromModel($fresh)))->response(Request::create('/'))->getData(true)['data'];

    return $data;
}

// ===========================================================================
// 1. send-with-attachments persists rows (1 and 2 items, order preserved)
// ===========================================================================

it('persists one attachment row per AttachmentData linked by message_id', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);

    $message = attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'with a file',
        contributions: ['attachments' => [
            attachStaged(new AttachmentData(
                type: MediaKind::Image,
                url: 'https://cdn.test/p.jpg',
                sizeBytes: 2048,
                name: 'p.jpg',
                meta: ['width' => 800, 'height' => 600],
            ), $sender, $channel),
        ]],
    ));

    $rows = Attachment::query()
        ->where('message_id', $message->getKey())
        ->get();

    expect($rows)->toHaveCount(1);

    $row = $rows->first();

    expect($row->type)->toBe(MediaKind::Image)
        ->and($row->url)->toBe('https://cdn.test/p.jpg')
        ->and($row->size_bytes)->toBe(2048)
        ->and($row->name)->toBe('p.jpg')
        ->and($row->meta)->toBe(['width' => 800, 'height' => 600]);
});

it('locks all staged rows in one read and keeps the requested order', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);
    $channelId = (string) $channel->getKey();
    $message = attachService()->send(new SendMessageInput(channelId: $channelId, sender: $sender, body: 'files'));
    $first = attachStaged(new AttachmentData(MediaKind::Image, 'https://cdn.test/a.jpg', 10), $sender, $channel);
    $second = attachStaged(new AttachmentData(MediaKind::Image, 'https://cdn.test/b.jpg', 20), $sender, $channel);

    $reads = [];
    DB::listen(function ($query) use (&$reads): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'attachments')) {
            $reads[] = $query->sql;
        }
    });
    DB::transaction(fn () => app(EloquentAttachmentStoreRepository::class)->finalizeForMessage(
        (string) $message->getKey(), [$second, $first], $sender, $channelId,
    ));

    expect($reads)->toHaveCount(1)
        ->and($reads[0])->toMatch('/order by [`"]?id[`"]?/i')
        ->and(Attachment::query()->where('message_id', $message->getKey())->orderBy('position')->pluck('url')->all())
        ->toBe(['https://cdn.test/b.jpg', 'https://cdn.test/a.jpg']);
});

it('persists two attachments preserving order (index 0/1 map to the right rows)', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);

    $message = attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'two files',
        contributions: ['attachments' => [
            attachStaged(new AttachmentData(
                type: MediaKind::Image,
                url: 'https://cdn.test/first.jpg',
                sizeBytes: 1024,
                name: 'first.jpg',
            ), $sender, $channel),
            attachStaged(new AttachmentData(
                type: MediaKind::Document,
                url: 'https://cdn.test/second.pdf',
                sizeBytes: 4096,
                name: 'second.pdf',
            ), $sender, $channel),
        ]],
    ));

    // Order preserved: the message's HasMany (insertion order on the auto id) maps
    // index 0 -> first.jpg, index 1 -> second.pdf.
    $rows = Attachment::query()->where('message_id', $message->getKey())->orderBy('created_at')->orderBy('id')->get()->values();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->url)->toBe('https://cdn.test/first.jpg')
        ->and($rows[0]->type)->toBe(MediaKind::Image)
        ->and($rows[1]->url)->toBe('https://cdn.test/second.pdf')
        ->and($rows[1]->type)->toBe(MediaKind::Document);
});

// ===========================================================================
// 2. read-back exposes attachments[]; no-attachments -> empty array
// ===========================================================================

it('exposes the persisted attachments[] in the read-back MessageResource', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);

    $message = attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'with files',
        contributions: ['attachments' => [
            attachStaged(new AttachmentData(
                type: MediaKind::Image,
                url: 'https://cdn.test/a.jpg',
                sizeBytes: 111,
                name: 'a.jpg',
                meta: ['width' => 10],
            ), $sender, $channel),
            attachStaged(new AttachmentData(
                type: MediaKind::Voice,
                url: 'https://cdn.test/b.ogg',
                sizeBytes: 222,
                name: 'b.ogg',
                meta: ['duration_ms' => 18342],
            ), $sender, $channel),
        ]],
    ));

    $payload = attachReadBack($message);

    expect($payload['attachments'])->toHaveCount(2)
        ->and($payload['attachments'][0])->toBe([
            'type' => 'image',
            'url' => 'https://cdn.test/a.jpg',
            'size_bytes' => 111,
            'name' => 'a.jpg',
            'meta' => ['width' => 10],
            'index' => 0,
        ])
        ->and($payload['attachments'][1])->toBe([
            'type' => 'voice',
            'url' => 'https://cdn.test/b.ogg',
            'size_bytes' => 222,
            'name' => 'b.ogg',
            'meta' => ['duration_ms' => 18342],
            'index' => 1,
        ]);
});

it('carries attachments[] identically on the send response as on a read-back', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);

    // PersistAttachments eager-loads the rows onto the context message, so the send
    // response (the returned model) already exposes attachments[] — no re-read.
    $message = attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'echo',
        contributions: ['attachments' => [
            attachStaged(new AttachmentData(
                type: MediaKind::Document,
                url: 'https://cdn.test/doc.pdf',
                sizeBytes: 999,
                name: 'doc.pdf',
                meta: ['pages' => 3],
            ), $sender, $channel),
        ]],
    ));

    // The returned model already has attachments loaded (send response path).
    /** @var array<string, mixed> $sendResponse */
    $sendResponse = MessageResource::make(app(MessageViewMapper::class)->map($message, app(ScopeResolver::class)->spaceFromModel($message)))->response(Request::create('/'))->getData(true)['data'];
    $readBack = attachReadBack($message);

    expect($sendResponse['attachments'])->toBe($readBack['attachments'])
        ->and($sendResponse['attachments'])->toBe([[
            'type' => 'document',
            'url' => 'https://cdn.test/doc.pdf',
            'size_bytes' => 999,
            'name' => 'doc.pdf',
            'meta' => ['pages' => 3],
            'index' => 0,
        ]]);
});

it('exposes an empty attachments[] for a message sent without attachments', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);

    $message = attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'no files here',
    ));

    $payload = attachReadBack($message);

    // whenLoaded on an empty-but-loaded relation -> an empty list (not omitted).
    expect($payload)->toHaveKey('attachments')
        ->and($payload['attachments'])->toBe([]);
});

// ===========================================================================
// 3. STORAGE_ATTACHMENT resolvability — the whole point of the slice.
//    A chatom.voice-message / chatom.image node's attachmentIndex resolves to the
//    persisted attachment on read-back, and its meta rides along (voice:
//    the server-probed duration_ms 18342).
// ===========================================================================

it('resolves a chatom.voice-message node attachmentIndex to the persisted voice attachment on read-back', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.voice-message',
                    'instanceId' => 'v-1',
                    'version' => 1,
                    'fallbackText' => '[voice]',
                    'data' => ['attachmentIndex' => 0],
                ],
            ],
        ],
    ]);

    $message = attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
        contributions: ['attachments' => [
            attachStaged(new AttachmentData(
                type: MediaKind::Voice,
                url: 'https://cdn.test/note.ogg',
                sizeBytes: 4096,
                name: 'note.ogg',
                // The upload path filled duration_ms from the server-side probe
                // (FakeMediaProbe canned value) — persisted AS-IS here.
                meta: ['duration_ms' => FakeMediaProbe::DURATION_MS],
            ), $sender, $channel),
        ]],
    ));

    $payload = attachReadBack($message);

    // The voice extension node carries attachmentIndex 0.
    $voiceNode = collect($payload['nodes'])
        ->first(fn (array $ext): bool => ($ext['type'] ?? null) === 'chatom.voice-message');

    expect($voiceNode)->not->toBeNull()
        ->and($voiceNode['data']['attachmentIndex'])->toBe(0);

    // attachmentIndex 0 resolves into the read-back attachments[] and carries the
    // server-probed duration_ms.
    $referenced = $payload['attachments'][$voiceNode['data']['attachmentIndex']];

    expect($referenced['type'])->toBe('voice')
        ->and($referenced['meta']['duration_ms'])->toBe(FakeMediaProbe::DURATION_MS);
});

it('resolves a chatom.image node attachmentIndex to the persisted image attachment on read-back', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.image',
                    'instanceId' => 'i-1',
                    'version' => 1,
                    'fallbackText' => '[image]',
                    'data' => ['attachmentIndex' => 0, 'alt' => 'a cat'],
                ],
            ],
        ],
    ]);

    $message = attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
        contributions: ['attachments' => [
            attachStaged(new AttachmentData(
                type: MediaKind::Image,
                url: 'https://cdn.test/cat.jpg',
                sizeBytes: 3210,
                name: 'cat.jpg',
                meta: ['width' => 640, 'height' => 480],
            ), $sender, $channel),
        ]],
    ));

    $payload = attachReadBack($message);

    $imageNode = collect($payload['nodes'])
        ->first(fn (array $ext): bool => ($ext['type'] ?? null) === 'chatom.image');

    expect($imageNode)->not->toBeNull()
        ->and($imageNode['data']['attachmentIndex'])->toBe(0);

    $referenced = $payload['attachments'][$imageNode['data']['attachmentIndex']];

    expect($referenced['type'])->toBe('image')
        ->and($referenced['url'])->toBe('https://cdn.test/cat.jpg')
        ->and($referenced['meta'])->toBe(['width' => 640, 'height' => 480]);
});

// ===========================================================================
// 4. meta AS-IS + empty -> null
// ===========================================================================

it('persists an empty meta as null (matching the extra_data convention)', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);

    $message = attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'meta empty',
        contributions: ['attachments' => [
            attachStaged(new AttachmentData(
                type: MediaKind::Document,
                url: 'https://cdn.test/x.pdf',
                sizeBytes: 12,
                name: 'x.pdf',
                meta: [],
            ), $sender, $channel),
        ]],
    ));

    $row = Attachment::query()->where('message_id', $message->getKey())->firstOrFail();

    // Persisted AS-IS: empty -> null column. The array cast reads it back as null.
    expect($row->getRawOriginal('meta'))->toBeNull()
        ->and($row->meta)->toBeNull();

    // The resource normalizes a null meta to an empty array on read-back.
    $payload = attachReadBack($message);
    expect($payload['attachments'][0]['meta'])->toBe([]);
});

it('round-trips a populated meta intact', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);

    $meta = ['width' => 1920, 'height' => 1080, 'waveform' => [1, 2, 3], 'nested' => ['a' => 'b']];

    $message = attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'meta full',
        contributions: ['attachments' => [
            attachStaged(new AttachmentData(
                type: MediaKind::Video,
                url: 'https://cdn.test/clip.mp4',
                sizeBytes: 500000,
                name: 'clip.mp4',
                meta: $meta,
            ), $sender, $channel),
        ]],
    ));

    $row = Attachment::query()->where('message_id', $message->getKey())->firstOrFail();

    expect($row->meta)->toBeSameJson($meta);

    $payload = attachReadBack($message);
    expect($payload['attachments'][0]['meta'])->toBeSameJson($meta);
});

// ===========================================================================
// 5. N+1 guard — a history PAGE with several messages, each with attachments,
//    loads attachments in ONE bounded eager query, not one-per-message.
// ===========================================================================

it('eager-loads attachments across a history page without N+1', function (): void {
    $sender = attachSender('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = attachChannel($sender);

    // Five messages, each carrying two attachments.
    foreach (range(1, 5) as $i) {
        attachService()->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: "m{$i}",
            contributions: ['attachments' => [
                attachStaged(new AttachmentData(
                    type: MediaKind::Image,
                    url: "https://cdn.test/{$i}-a.jpg",
                    sizeBytes: 100 + $i,
                    name: "{$i}-a.jpg",
                ), $sender, $channel),
                attachStaged(new AttachmentData(
                    type: MediaKind::Document,
                    url: "https://cdn.test/{$i}-b.pdf",
                    sizeBytes: 200 + $i,
                    name: "{$i}-b.pdf",
                ), $sender, $channel),
            ]],
        ));
    }

    // Count the queries that touch the attachments table while reading the page.
    $attachmentQueries = [];
    DB::listen(function ($query) use (&$attachmentQueries): void {
        if (str_contains($query->sql, 'attachment')) {
            $attachmentQueries[] = $query->sql;
        }
    });

    $response = $this->getJson(
        route('chatom.messages.index', ['channel' => $channel->getKey()]),
        ['X-Chatom-Actor' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148'],
    )->assertOk();

    // Every one of the five messages carries its two attachments in the payload...
    $messages = $response->json('data');
    expect($messages)->toHaveCount(5);
    foreach ($messages as $message) {
        expect($message['attachments'])->toHaveCount(2);
    }

    // ...yet attachments were fetched in a SINGLE eager query, not one-per-message.
    expect($attachmentQueries)->toHaveCount(1);
});

// ===========================================================================
// 6. transactional boundary — a rejected send leaves NO orphan attachment rows
//    (rows exist iff the message exists).
// ===========================================================================

it('leaves no attachment rows when the send is rejected before the boundary', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);

    // A javascript: link is rejected by ValidateContent BEFORE the PersistMessage
    // boundary, rolling back the whole send — no message, hence no attachment rows.
    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']],
            ]],
        ],
    ]);

    expect(fn () => attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
        contributions: ['attachments' => [
            new AttachmentData(
                type: MediaKind::Image,
                url: 'https://cdn.test/orphan.jpg',
                sizeBytes: 128,
                name: 'orphan.jpg',
            ),
        ]],
    )))->toThrow(MessageRejectedException::class);

    // rows exist iff the message exists: neither does.
    expect(Message::query()->count())->toBe(0)
        ->and(Attachment::query()->count())->toBe(0);
});

// ===========================================================================
// 7. whenLoaded consistency — the SEND RESPONSE (the returned model, NOT a
//    re-read) exposes attachments[] even for a message with none, because
//    PersistAttachments always loads the relation. Pins the load-always fix so
//    a client never sees the key on history but missing on the send response.
// ===========================================================================

it('exposes an empty attachments[] on the send response itself (no re-read)', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);

    $message = attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'no files, but the key must be present',
    ));

    // The RETURNED model (send-response path) — not a fresh re-read — must map to a view that emits the key.
    /** @var array<string, mixed> $sendResponse */
    $sendResponse = MessageResource::make(app(MessageViewMapper::class)->map($message, app(ScopeResolver::class)->spaceFromModel($message)))->response(Request::create('/'))->getData(true)['data'];

    expect($sendResponse)->toHaveKey('attachments')
        ->and($sendResponse['attachments'])->toBe([]);
});

// ===========================================================================
// 8. idempotent resend — a second send with the same client_message_id neither
//    duplicates attachment rows nor (with an empty payload) wipes the first
//    send's rows. Mirrors PersistMentions' idempotency contract.
// ===========================================================================

it('does not duplicate attachment rows for an idempotent resend with the same payload', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);

    $payload = [
        'channelId' => (string) $channel->getKey(),
        'sender' => $sender,
        'body' => 'resend me',
        'clientMessageId' => 'cmid-attach-1',
        'contributions' => ['attachments' => [
            attachStaged(new AttachmentData(
                type: MediaKind::Image,
                url: 'https://cdn.test/dup.jpg',
                sizeBytes: 321,
                name: 'dup.jpg',
            ), $sender, $channel),
        ]],
    ];

    $first = attachService()->send(new SendMessageInput(...$payload));
    $second = attachService()->send(new SendMessageInput(...$payload));

    // Same message (idempotent), and exactly ONE attachment row total — not two.
    expect($second->getKey())->toBe($first->getKey())
        ->and(Attachment::query()->where('message_id', $first->getKey())->count())->toBe(1)
        ->and(Attachment::query()->count())->toBe(1);
});

it('does not wipe persisted attachments on an idempotent resend carrying an empty payload', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);

    $base = [
        'channelId' => (string) $channel->getKey(),
        'sender' => $sender,
        'body' => 'first with a file',
        'clientMessageId' => 'cmid-attach-2',
    ];

    // First send carries an attachment.
    $first = attachService()->send(new SendMessageInput(
        ...$base,
        contributions: ['attachments' => [
            attachStaged(new AttachmentData(
                type: MediaKind::Voice,
                url: 'https://cdn.test/keep.ogg',
                sizeBytes: 654,
                name: 'keep.ogg',
                meta: ['duration_ms' => 4200],
            ), $sender, $channel),
        ]],
    ));

    // Resend with the SAME client_message_id but NO attachments must not delete the
    // row the first send persisted (the write is guarded; only the load runs).
    $second = attachService()->send(new SendMessageInput(...$base));

    expect($second->getKey())->toBe($first->getKey())
        ->and(Attachment::query()->where('message_id', $first->getKey())->count())->toBe(1);

    $row = Attachment::query()->where('message_id', $first->getKey())->firstOrFail();
    expect($row->url)->toBe('https://cdn.test/keep.ogg')
        ->and($row->meta)->toBe(['duration_ms' => 4200]);
});

// ===========================================================================
// 9. search results carry attachments[] — the hits are hydrated by core like history,
//    so a search hit is not silently stripped of its attachments.
// ===========================================================================

it('includes attachments[] on search hits', function (): void {
    $sender = attachSender('f6777f75-a72a-bf7b-2ecc-e3b51f5a98d8');
    $channel = attachChannel($sender);

    attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'a searchable needle body',
        contributions: ['attachments' => [
            attachStaged(new AttachmentData(
                type: MediaKind::Image,
                url: 'https://cdn.test/found.jpg',
                sizeBytes: 777,
                name: 'found.jpg',
                meta: ['width' => 12],
            ), $sender, $channel),
        ]],
    ));

    $response = $this->getJson(
        route('chatom.channels.search', ['channel' => $channel->getKey(), 'q' => 'needle']),
        ['X-Chatom-Actor' => 'f6777f75-a72a-bf7b-2ecc-e3b51f5a98d8'],
    )->assertOk();

    $hits = $response->json('data');

    expect($hits)->toHaveCount(1)
        ->and($hits[0]['attachments'])->toHaveCount(1)
        ->and($hits[0]['attachments'][0])->toBe([
            'type' => 'image',
            'url' => 'https://cdn.test/found.jpg',
            'size_bytes' => 777,
            'name' => 'found.jpg',
            'meta' => ['width' => 12],
            'index' => 0,
        ]);
});

it('rejects an arbitrary attachment URL and rolls the message back', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);

    expect(fn () => attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'unvalidated reference',
        contributions: ['attachments' => [new AttachmentData(MediaKind::Image, 'https://untrusted.test/fake.png', 1)]],
    )))->toThrow(MessageRejectedException::class);

    expect(Message::query()->count())->toBe(0)
        ->and(Attachment::query()->count())->toBe(0);
});

it('binds a staged token to the uploader and channel', function (): void {
    $owner = attachSender();
    $other = attachSender('819d33f2-58ad-419c-b05e-dd0c2f6ecc75');
    $channel = attachChannel($owner);
    $otherChannel = attachChannel($owner);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $other->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);
    $staged = attachStaged(new AttachmentData(MediaKind::Image, 'https://cdn.test/owned.png', 10), $owner, $channel);

    foreach ([[$other, $channel], [$owner, $otherChannel]] as [$sender, $target]) {
        expect(fn () => attachService()->send(new SendMessageInput(
            channelId: (string) $target->getKey(),
            sender: $sender,
            body: 'wrong owner or channel',
            contributions: ['attachments' => [$staged]],
        )))->toThrow(MessageRejectedException::class);
    }

    expect(Attachment::query()->findOrFail($staged->url)->state)->toBe(MediaState::Validated)
        ->and(Message::query()->count())->toBe(0);
});

it('uses server-owned attachment metadata and rejects a changed type or size', function (): void {
    $sender = attachSender();
    $channel = attachChannel($sender);
    $staged = attachStaged(new AttachmentData(
        MediaKind::Image,
        'https://cdn.test/verified.png',
        10,
        'verified.png',
        ['width' => 40],
    ), $sender, $channel);

    expect(fn () => attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'wrong size',
        contributions: ['attachments' => [new AttachmentData(MediaKind::Image, $staged->url, 1)]],
    )))->toThrow(MessageRejectedException::class);

    $message = attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'server metadata wins',
        contributions: ['attachments' => [new AttachmentData(MediaKind::Image, $staged->url, 10, 'spoofed.png', ['width' => 999])]],
    ));

    $row = Attachment::query()->where('message_id', $message->getKey())->sole();
    expect($row->name)->toBe('verified.png')
        ->and($row->meta)->toBe(['width' => 40]);

    expect(fn () => attachService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'token replay',
        contributions: ['attachments' => [$staged]],
    )))->toThrow(MessageRejectedException::class);
});
