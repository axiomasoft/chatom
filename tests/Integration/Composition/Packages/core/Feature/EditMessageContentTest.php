<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\PlainTextRenderer;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Support\Internal\CanonicalJson;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/**
 * Drives the content-aware edit path on the default-space SQLite
 * schema with the Null broadcast driver, mirroring MessagePipelineTest /
 * SendContentDocumentTest. MessageService::edit() re-validates the canonical
 * `content` document through the SAME DocumentValidator the send path uses and
 * re-derives the plaintext `body` through PlainTextRenderer, updating BOTH columns
 * atomically — the regression guard for the major desync finding.
 *
 * Proves:
 *   - a structural content edit updates content AND the re-derived body;
 *   - a plain-string edit wraps into a single-paragraph doc and updates both;
 *   - an invalid edit doc (unknown node / bad protocol / nested forbidden child)
 *     is rejected content_invalid:* and the message is NOT mutated;
 *   - an oversized edit is rejected content_invalid:content_too_large unmutated;
 *   - after any accepted edit, content and body stay consistent (no desync).
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    // A header-driven ActorProvider (mirrors HttpAccessLayerTest) so the HTTP-edge
    // edit cases below can act as the message owner via X-Chatom-Actor.
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : editSender($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return editSender($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
});

/**
 * Minimal Actor test double — the send pipeline takes a member object.
 */
function editSender(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a'): Actor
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
 * lets the seed send through.
 */
function editChannel(Actor $sender): Channel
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

function editService(): MessageService
{
    return app(MessageService::class);
}

/**
 * Send a seed message (plain body) so an edit has something to mutate.
 */
function editSeedMessage(Actor $sender, Channel $channel, string $body = 'original'): Message
{
    return editService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: $body,
    ));
}

// ---------------------------------------------------------------------------
// structural content edit — updates BOTH content and the re-derived body
// ---------------------------------------------------------------------------

it('edits with a structural content doc and updates content + the re-derived body', function (): void {
    $sender = editSender();
    $channel = editChannel($sender);
    $message = editSeedMessage($sender, $channel);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'edited '],
                ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => '9f9d51bc-70ef-21ca-5c14-f307980a29d8', 'label' => '@Bob']],
            ]],
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'line two'],
            ]],
        ],
    ]);

    $edited = editService()->edit($message, EditMessageInput::forMessage($message, body: '', content: $document), editSender((string) $message->sender_id));

    $fresh = $edited->fresh();

    // body is the server-derived PlainTextRenderer projection of the NEW doc...
    $expectedBody = app(PlainTextRenderer::class)->render($document);

    expect($fresh->body)->toBe($expectedBody)
        ->and($fresh->body)->toBe("edited @Bob\n\nline two")
        // ...and the canonical content column is the new document.
        ->and(CanonicalJson::of($fresh->content))->toBe(CanonicalJson::of([
            'schemaVersion' => MessageDocument::SCHEMA_VERSION,
            'type' => 'doc',
            'content' => $document->content,
        ]));
});

// ---------------------------------------------------------------------------
// plain-string edit — wraps into a single-paragraph doc, updates both columns
// ---------------------------------------------------------------------------

it('wraps a plain-string edit into a single-paragraph doc and updates both columns', function (): void {
    $sender = editSender();
    $channel = editChannel($sender);
    $message = editSeedMessage($sender, $channel);

    // No content doc => EditMessageInput.content is null => edit() wraps the body
    // into a single-paragraph document (back-compat), exactly like send.
    $edited = editService()->edit($message, EditMessageInput::forMessage($message, body: 'just plain text'), editSender((string) $message->sender_id));

    $fresh = $edited->fresh();

    expect($fresh->body)->toBe('just plain text')
        ->and(CanonicalJson::of($fresh->content))->toBe(CanonicalJson::of([
            'schemaVersion' => MessageDocument::SCHEMA_VERSION,
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'just plain text'],
                ]],
            ],
        ]));
});

// ---------------------------------------------------------------------------
// invalid edit docs — rejected content_invalid:*, message NOT mutated
// ---------------------------------------------------------------------------

it('rejects an invalid edit document and does not mutate the message', function (string $reason, array $content): void {
    $sender = editSender();
    $channel = editChannel($sender);
    $message = editSeedMessage($sender, $channel, body: 'untouched');

    $before = $message->fresh();

    $document = MessageDocument::fromArray(['type' => 'doc', 'content' => $content]);

    try {
        editService()->edit($message, EditMessageInput::forMessage($message, body: '', content: $document), editSender((string) $message->sender_id));
        $this->fail("Expected MessageRejectedException [{$reason}] for an invalid edit document.");
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe($reason);
    }

    // The message is untouched: body, content and edited_at are all as seeded.
    $after = $message->fresh();

    expect($after->body)->toBe('untouched')
        ->and($after->body)->toBe($before->body)
        ->and($after->content)->toBe($before->content)
        ->and($after->edited_at)->toBeNull();
})->with([
    'unknown block node' => [
        'content_invalid:block_node_not_allowed:heading',
        [['type' => 'heading', 'content' => [['type' => 'text', 'text' => 'no']]]],
    ],
    'disallowed link protocol' => [
        'content_invalid:link_protocol_not_allowed:javascript',
        [['type' => 'paragraph', 'content' => [
            ['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']],
        ]]],
    ],
    'nested forbidden child under a link' => [
        'content_invalid:inline_node_not_allowed:evilNode',
        [['type' => 'paragraph', 'content' => [
            [
                'type' => 'link',
                'attrs' => ['href' => 'https://example.test'],
                'content' => [['type' => 'evilNode']],
            ],
        ]]],
    ],
]);

it('rejects an oversized edit document and does not mutate the message', function (): void {
    $sender = editSender();
    $channel = editChannel($sender);
    $message = editSeedMessage($sender, $channel, body: 'untouched');

    // The same size bound the send path applies holds on edit, because
    // edit() reuses the DocumentValidator which enforces it inside validate().
    ChatomConfig::set('chatom.messages.max_content_bytes', 256);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => str_repeat('a', 1024)],
            ]],
        ],
    ]);

    try {
        editService()->edit($message, EditMessageInput::forMessage($message, body: '', content: $document), editSender((string) $message->sender_id));
        $this->fail('Expected MessageRejectedException for an oversized edit document.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:content_too_large');
    }

    $after = $message->fresh();

    expect($after->body)->toBe('untouched')
        ->and($after->edited_at)->toBeNull();
});

// ---------------------------------------------------------------------------
// regression — content and body stay consistent after an edit (no desync)
// ---------------------------------------------------------------------------

it('keeps content and body consistent after an edit (regression for the desync finding)', function (): void {
    $sender = editSender();
    $channel = editChannel($sender);

    // Seed with one structural doc, then edit to a DIFFERENT structural doc: the
    // stored body must be the projection of the stored content, not the stale
    // projection of the original — the regression the FIX closes.
    $message = editService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: MessageDocument::fromArray([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'first version']]],
            ],
        ]),
    ));

    $newDocument = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'rewritten '],
                ['type' => 'emoji', 'attrs' => ['emoji' => '🎉']],
            ]],
        ],
    ]);

    editService()->edit($message, EditMessageInput::forMessage($message, body: '', content: $newDocument), editSender((string) $message->sender_id));

    $fresh = $message->fresh();

    // The stored body equals the renderer's projection of the STORED content doc.
    $storedDocument = MessageDocument::fromArray($fresh->content);

    expect($fresh->body)->toBe(app(PlainTextRenderer::class)->render($storedDocument))
        ->and($fresh->body)->toBe('rewritten 🎉')
        // and it is NOT the stale projection of the original document.
        ->and($fresh->body)->not->toBe('first version');
});

// ---------------------------------------------------------------------------
// HTTP edge — PATCH messages/{message} edits content + body through the route,
// and EditMessageRequest's contentSizeRule turns away an oversized edit (422
// request validation, distinct from the pipe-level rejection).
// ---------------------------------------------------------------------------

it('edits content + body through the real PATCH route', function (): void {
    $sender = editSender('25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $channel = editChannel($sender);
    $message = editSeedMessage($sender, $channel, body: 'before edit');

    $this->patchJson(
        route('chatom.messages.update', ['message' => $message->getKey()]),
        [
            'revision' => (int) $message->fresh()->revision,
            'content' => [
                'type' => 'doc',
                'content' => [
                    ['type' => 'paragraph', 'content' => [
                        ['type' => 'text', 'text' => 'after edit'],
                    ]],
                ],
            ],
        ],
        ['X-Chatom-Actor' => '25f2b827-1f7f-fa7e-5a33-96421f54155f'],
    )->assertOk()
        ->assertJsonPath('data.body', 'after edit')
        ->assertJsonPath('data.content.type', 'doc')
        ->assertJsonPath('data.content.schemaVersion', MessageDocument::SCHEMA_VERSION);

    $fresh = $message->fresh();

    expect($fresh->body)->toBe('after edit')
        ->and(CanonicalJson::of($fresh->content['content']))->toBe(CanonicalJson::of([
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'after edit'],
            ]],
        ]));
});

it('422s an oversized edit content payload at the HTTP edge (request validation)', function (): void {
    $sender = editSender('25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $channel = editChannel($sender);
    $message = editSeedMessage($sender, $channel, body: 'untouched');

    ChatomConfig::set('chatom.messages.max_content_bytes', 256);

    $this->patchJson(
        route('chatom.messages.update', ['message' => $message->getKey()]),
        [
            'revision' => (int) $message->fresh()->revision,
            'content' => [
                'type' => 'doc',
                'content' => [
                    ['type' => 'paragraph', 'content' => [
                        ['type' => 'text', 'text' => str_repeat('a', 1024)],
                    ]],
                ],
            ],
        ],
        ['X-Chatom-Actor' => '25f2b827-1f7f-fa7e-5a33-96421f54155f'],
    )->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/content']);

    // The message is untouched — request validation aborted before the service.
    $fresh = $message->fresh();

    expect($fresh->body)->toBe('untouched')
        ->and($fresh->edited_at)->toBeNull();
});
