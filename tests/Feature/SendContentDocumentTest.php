<?php

declare(strict_types=1);

use Chatom\Content\ChatomDocument;
use Chatom\Contracts\Chatable;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Members\MemberRole;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Http\Resources\MessageResource;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Mentions\Mention;
use Chatom\Models\Messages\Message;
use Chatom\Services\Messages\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/**
 * Drives the document write path end-to-end (slice 1, Part 0): the new first
 * pipe ValidateContent validates the canonical `content` document against the v1
 * node allowlist, derives the plaintext `body`, and PersistMessage stores BOTH
 * the document and the derived body. Runs on the default-panel SQLite schema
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
    config()->set('chatom.drivers.broadcast', 'null');
});

/**
 * Minimal Chatable test double — the send pipeline takes a participant object,
 * not an id.
 */
function contentSender(string|int $id = 'sender-1'): Chatable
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
function contentChannel(Chatable $sender): Channel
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

function contentService(): MessageService
{
    return app(MessageService::class);
}

// ---------------------------------------------------------------------------
// happy path — a content doc persists content + derived body
// ---------------------------------------------------------------------------

it('persists the content document and its derived plaintext body', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $document = ChatomDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'hey '],
                ['type' => 'mention', 'attrs' => ['userId' => 'alice', 'label' => '@Alice']],
            ]],
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'second line'],
            ]],
        ],
    ]);

    $message = contentService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    $fresh = $message->fresh();

    expect($fresh->content)->toBe([
        'schemaVersion' => ChatomDocument::SCHEMA_VERSION,
        'type' => 'doc',
        'content' => $document->content,
    ])
        // the body is the server-derived plaintext projection
        ->and($fresh->body)->toBe("hey @Alice\n\nsecond line")
        ->and(Message::query()->count())->toBe(1);
});

it('persists mention rows extracted from the content document', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $document = ChatomDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'mention', 'attrs' => ['userId' => 'alice']],
                ['type' => 'text', 'text' => ' '],
                ['type' => 'mention', 'attrs' => ['userId' => 'bob']],
            ]],
        ],
    ]);

    $message = contentService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    $userIds = Mention::query()
        ->where('message_id', $message->getKey())
        ->pluck('user_id')
        ->map('strval')
        ->sort()
        ->values()
        ->all();

    expect($userIds)->toBe(['alice', 'bob']);
});

// ---------------------------------------------------------------------------
// plain-string send — wrapped into a single-paragraph doc, persists both
// ---------------------------------------------------------------------------

it('wraps a plain-string body into a document and persists content + body', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $message = contentService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'just a plain string',
    ));

    $fresh = $message->fresh();

    expect($fresh->body)->toBe('just a plain string')
        ->and($fresh->content)->toBe([
            'schemaVersion' => ChatomDocument::SCHEMA_VERSION,
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'just a plain string'],
                ]],
            ],
        ]);
});

// ---------------------------------------------------------------------------
// invalid doc — rolls back the WHOLE send (no message row)
// ---------------------------------------------------------------------------

it('rolls back the whole send when the content document is invalid', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    // A javascript: link is rejected by the write-boundary allowlist.
    $document = ChatomDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']],
            ]],
        ],
    ]);

    try {
        contentService()->send(new SendMessageData(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: $document,
        ));
        $this->fail('Expected MessageRejectedException for an invalid content document.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:link_protocol_not_allowed:javascript')
            // nothing persisted — the reject fires before the PersistMessage boundary
            ->and(Message::query()->count())->toBe(0);
    }
});

it('rejects an unknown node type before persisting anything', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $document = ChatomDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'heading', 'content' => [['type' => 'text', 'text' => 'nope']]],
        ],
    ]);

    try {
        contentService()->send(new SendMessageData(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: $document,
        ));
        $this->fail('Expected MessageRejectedException for an unknown block node.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:block_node_not_allowed:heading')
            ->and(Message::query()->count())->toBe(0);
    }
});

// ---------------------------------------------------------------------------
// empty doc with no attachments — rejected as empty_message
// ---------------------------------------------------------------------------

it('rejects an empty content document with no attachments as empty_message', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $document = ChatomDocument::fromArray(['type' => 'doc', 'content' => []]);

    try {
        contentService()->send(new SendMessageData(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: $document,
        ));
        $this->fail('Expected MessageRejectedException for an empty document.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('empty_message')
            ->and(Message::query()->count())->toBe(0);
    }
});

// ---------------------------------------------------------------------------
// shape-only extension seam — an arbitrary slug currently persists (slice-3 TODO)
// ---------------------------------------------------------------------------

it('persists a content doc carrying an arbitrary-slug extension node (shape-only seam)', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $document = ChatomDocument::fromArray([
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

    $message = contentService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    $fresh = $message->fresh();

    expect(Message::query()->count())->toBe(1)
        // the extension fallbackText becomes the derived body
        ->and($fresh->body)->toBe('[custom]')
        ->and($fresh->content['content'][0]['attrs']['ext'])->toBe('totally.unregistered-slug');
});

// ---------------------------------------------------------------------------
// read surface — MessageResource emits `content`
// ---------------------------------------------------------------------------

it('emits the content document in the MessageResource payload', function (): void {
    $sender = contentSender();
    $channel = contentChannel($sender);

    $document = ChatomDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'render me']]],
        ],
    ]);

    $message = contentService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    $payload = MessageResource::make($message->fresh())->toArray(Request::create('/'));

    expect($payload)->toHaveKey('content')
        ->and($payload['content'])->toBe([
            'schemaVersion' => ChatomDocument::SCHEMA_VERSION,
            'type' => 'doc',
            'content' => $document->content,
        ])
        ->and($payload['body'])->toBe('render me');
});
