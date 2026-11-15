<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Support\Internal\CanonicalJson;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/**
 * Drives the document write path end-to-end: the first
 * pipe ValidateContent validates the canonical `content` document against the v1
 * node allowlist, derives the plaintext `body`, and PersistMessage stores BOTH
 * the document and the derived body. Runs on the default-space SQLite schema
 * with the Null broadcast driver, exactly like MessagePipelineTest.
 *
 * Proves:
 *   - a structured content doc persists `content` + the derived `body`;
 *   - an invalid doc rolls back the WHOLE send (no message row);
 *   - an empty doc with no attachments is rejected as empty_message;
 *   - MessageResource emits `content`;
 *   - a plain-string body send still works (wrapped) and persists both;
 *   - mention nodes in the content doc persist Mention rows.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    // A header-driven ActorProvider (mirrors HttpAccessLayerTest) so the HTTP-edge
    // cases below can act as a member via X-Chatom-Actor.
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : contentSender($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return contentSender($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
});

/**
 * Minimal Actor test double — the send pipeline takes a member object,
 * not an id.
 */
function contentSender(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a'): Actor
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
function contentChannel(Actor $sender): Channel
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

function contentService(): MessageService
{
    return app(MessageService::class);
}

// ---------------------------------------------------------------------------
// happy path — a content doc persists content + derived body
// ---------------------------------------------------------------------------

it('persists the message-document and its derived plaintext body', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'hey '],
                ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', 'label' => '@Alice']],
            ]],
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'second line'],
            ]],
        ],
    ]);

    $message = contentService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    $fresh = $message->fresh();

    expect(CanonicalJson::of($fresh->content))->toBe(CanonicalJson::of([
        'schemaVersion' => MessageDocument::SCHEMA_VERSION,
        'type' => 'doc',
        'content' => $document->content,
    ]))
        // the body is the server-derived plaintext projection
        ->and($fresh->body)->toBe("hey @Alice\n\nsecond line")
        ->and(Message::query()->count())->toBe(1);
});

it('persists mention rows extracted from the message-document', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c']],
                ['type' => 'text', 'text' => ' '],
                ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => '9f9d51bc-70ef-21ca-5c14-f307980a29d8']],
            ]],
        ],
    ]);

    $message = contentService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    $userIds = Mention::query()
        ->where('message_id', $message->getKey())
        ->pluck('actor_id')
        ->map('strval')
        ->sort()
        ->values()
        ->all();

    expect($userIds)->toBe(['6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', '9f9d51bc-70ef-21ca-5c14-f307980a29d8']);
});

// ---------------------------------------------------------------------------
// plain-string send — wrapped into a single-paragraph doc, persists both
// ---------------------------------------------------------------------------

it('wraps a plain-string body into a document and persists content + body', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $message = contentService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'just a plain string',
    ));

    $fresh = $message->fresh();

    expect($fresh->body)->toBe('just a plain string')
        ->and(CanonicalJson::of($fresh->content))->toBe(CanonicalJson::of([
            'schemaVersion' => MessageDocument::SCHEMA_VERSION,
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'just a plain string'],
                ]],
            ],
        ]));
});

// ---------------------------------------------------------------------------
// invalid doc — rolls back the WHOLE send (no message row)
// ---------------------------------------------------------------------------

it('rolls back the whole send when the message-document is invalid', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    // A javascript: link is rejected by the write-boundary allowlist.
    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']],
            ]],
        ],
    ]);

    try {
        contentService()->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: $document,
        ));
        $this->fail('Expected MessageRejectedException for an invalid message-document.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:link_protocol_not_allowed:javascript')
            // nothing persisted — the reject fires before the PersistMessage boundary
            ->and(Message::query()->count())->toBe(0);
    }
});

it('rejects an unknown node type before persisting anything', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'heading', 'content' => [['type' => 'text', 'text' => 'nope']]],
        ],
    ]);

    try {
        contentService()->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: $document,
        ));
        $this->fail('Expected MessageRejectedException for an unknown block node.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:block_node_not_allowed:heading')
            ->and(Message::query()->count())->toBe(0);
    }
});

// ---------------------------------------------------------------------------
// empty doc with no attachments — rejected as empty_message
// ---------------------------------------------------------------------------

it('rejects an empty message-document with no attachments as empty_message', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $document = MessageDocument::fromArray(['type' => 'doc', 'content' => []]);

    try {
        contentService()->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: $document,
        ));
        $this->fail('Expected MessageRejectedException for an empty document.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('empty_message')
            ->and(Message::query()->count())->toBe(0);
    }
});

// ---------------------------------------------------------------------------
// extension registry allowlist — the slice-3 seam is now closed
// ---------------------------------------------------------------------------

it('rejects an extension node whose slug is not registered (registry allowlist)', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'totally.unregistered-slug',
                    'instanceId' => 'inst-1',
                    'version' => 1,
                    'fallbackText' => '[custom]',
                ],
            ],
        ],
    ]);

    expect(fn () => contentService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    )))
        ->toThrow(
            MessageRejectedException::class,
            'Extension [totally.unregistered-slug] is not registered.',
        );

    expect(Message::query()->count())->toBe(0);
});

it('persists a content doc carrying a registered built-in extension node', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => 'inst-1',
                    'version' => 1,
                    'fallbackText' => '[card] chatom.dev',
                    'data' => [
                        'url' => 'https://chatom.dev',
                        'title' => 'Chatom',
                    ],
                ],
            ],
        ],
    ]);

    $message = contentService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    $fresh = $message->fresh();

    expect(Message::query()->count())->toBe(1)
        // the extension fallbackText becomes the derived body
        ->and($fresh->body)->toBe('[card] chatom.dev')
        ->and($fresh->content['content'][0]['attrs']['ext'])->toBe('chatom.link-card');
});

// ---------------------------------------------------------------------------
// read surface — MessageResource emits `content`
// ---------------------------------------------------------------------------

it('emits the message-document in the MessageResource payload', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'render me']]],
        ],
    ]);

    $message = contentService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    $payload = MessageResource::make(app(MessageViewMapper::class)->map($message->fresh(), app(ScopeResolver::class)->spaceFromModel($message)))->toArray(Request::create('/'));

    expect($payload)->toHaveKey('content')
        ->and(CanonicalJson::of($payload['content']))->toBe(CanonicalJson::of([
            'schemaVersion' => MessageDocument::SCHEMA_VERSION,
            'type' => 'doc',
            'content' => $document->content,
        ]))
        ->and($payload['body'])->toBe('render me');
});

// ---------------------------------------------------------------------------
// total recursive validation rejects a forbidden node nested INSIDE an
// inline node's content[], and rolls back the whole send (pipe level), while the
// HTTP edge flattens the same rejection to the known message_rejected contract.
// ---------------------------------------------------------------------------

it('rolls back the send when an unknown node is nested under a link', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                [
                    'type' => 'link',
                    'attrs' => ['href' => 'https://example.test'],
                    'content' => [
                        ['type' => 'evilNode'],
                        ['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']],
                    ],
                ],
            ]],
        ],
    ]);

    try {
        contentService()->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: $document,
        ));
        $this->fail('Expected MessageRejectedException for an unknown node nested under a link.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:inline_node_not_allowed:evilNode')
            ->and(Message::query()->count())->toBe(0);
    }
});

it('rolls back the send when a content array sits on a leaf inline node', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    // A text node carrying a content[] is a smuggling vector for a nested
    // forbidden node — rejected at the domain layer with the precise reason.
    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'hi', 'content' => [['type' => 'evilNode']]],
            ]],
        ],
    ]);

    try {
        contentService()->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: $document,
        ));
        $this->fail('Expected MessageRejectedException for a content array on a text node.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:content_not_allowed:text')
            ->and(Message::query()->count())->toBe(0);
    }
});

it('flattens a nested-child rejection to message_rejected at the HTTP edge', function (): void {
    $sender = contentSender('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = contentChannel($sender);

    // The deep, nested rejection reaches the pipe (NOT the request size rule), so
    // the HTTP surface maps it to the known class-basename contract: 422
    // message_rejected. The precise content_invalid:* detail — previously lost at
    // the edge — is now ALSO surfaced as a distinct `reason` field, so
    // a client can branch on the specific cause without parsing the message.
    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['content' => [
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    [
                        'type' => 'link',
                        'attrs' => ['href' => 'https://example.test'],
                        'content' => [
                            ['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']],
                        ],
                    ],
                ]],
            ],
        ]],
        ['X-Chatom-Actor' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148'],
    )->assertStatus(422)
        ->assertJson(['code' => 'message_rejected'])
        ->assertJsonPath('reason', 'content_invalid:link_protocol_not_allowed:javascript');

    expect(Message::query()->count())->toBe(0);
});

// ---------------------------------------------------------------------------
// HTTP-edge size rejection: SendMessageRequest's contentSizeRule turns
// away an oversized content payload with a 422 from REQUEST validation (distinct
// from the pipe-level content_too_large rejection), before it reaches the pipe.
// ---------------------------------------------------------------------------

it('422s an oversized content payload at the HTTP edge (request validation)', function (): void {
    $sender = contentSender('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = contentChannel($sender);

    // A small HTTP-edge byte bound the single big text node blows past, so the
    // FormRequest's contentSizeRule closure fails BEFORE the controller/pipe runs:
    // a request-validation 422 with a `content` validation error (not the
    // message_rejected mapping the pipe would produce).
    ChatomConfig::set('chatom.messages.max_content_bytes', 256);

    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['content' => [
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => str_repeat('a', 1024)],
                ]],
            ],
        ]],
        ['X-Chatom-Actor' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148'],
    )->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/content']);

    expect(Message::query()->count())->toBe(0);
});

it('lets a content payload under the HTTP-edge size bound through (201)', function (): void {
    $sender = contentSender('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = contentChannel($sender);

    // The same bound that rejects the oversized payload above lets a small one
    // through — proving the rule is the size gate, not a blanket reject.
    ChatomConfig::set('chatom.messages.max_content_bytes', 4096);

    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['content' => [
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'small enough'],
                ]],
            ],
        ]],
        ['X-Chatom-Actor' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148'],
    )->assertCreated();

    expect(Message::query()->count())->toBe(1)
        ->and(app(MessageLimits::class)->maxContentBytes)->toBe(4096);
});
