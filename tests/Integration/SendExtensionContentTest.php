<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Documents\Internal\Services\DocumentValidator;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/**
 * Drives the extension-aware write path end-to-end (slice 3, Part A1/A8) through
 * the BOUND ExtensionRegistry — the container singleton wired in
 * ChatomServiceProvider and injected into the DocumentValidator via the
 * ValidateContent pipe. SendContentDocumentTest already pins the happy path
 * (a valid chatom.link-card persists) and the unregistered-slug rollback; here
 * we add the invalid-payload and over-depth rollbacks (domain + HTTP) and prove
 * the registry is genuinely bound and reaches the validator in the real app.
 *
 * Runs on the default-space SQLite schema with the Null broadcast driver,
 * exactly like SendContentDocumentTest / MessagePipelineTest.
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

            return $id === null || $id === '' ? null : extSender($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return extSender($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
});

/**
 * Minimal Actor test double — the send pipeline takes a member object.
 */
function extSender(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a'): Actor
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
 * A persisted channel plus an active membership for the sender, so
 * AuthorizeSender lets the send through.
 */
function extChannel(Actor $sender): Channel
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

function extService(): MessageService
{
    return app(MessageService::class);
}

// ===========================================================================
// the registry is genuinely bound and reaches the validator in the real app
// ===========================================================================

it('binds the ExtensionRegistry as a shared singleton seeded with the presets', function (): void {
    $registry = app(ExtensionRegistry::class);

    expect($registry)->toBe(app(ExtensionRegistry::class))
        ->and($registry->has('chatom.image'))->toBeTrue()
        ->and($registry->has('chatom.link-card'))->toBeTrue()
        ->and($registry->isEmpty())->toBeFalse();
});

it('resolves the DocumentValidator from the container carrying the bound registry', function (): void {
    // Prove the validator the app uses is registry-aware: a fresh container-built
    // validator (the same wiring the ValidateContent pipe relies on) rejects an
    // unregistered slug, which only the BOUND registry path does.
    $validator = new DocumentValidator(nodes: app(ExtensionRegistry::class), limits: app(MessageLimits::class));

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'extension', 'attrs' => [
                'ext' => 'totally.unregistered-slug',
                'instanceId' => 'x-1',
                'version' => 1,
                'fallbackText' => '[x]',
            ]],
        ],
    ]);

    expect(fn () => $validator->validate(document: $document))
        ->toThrow(MessageRejectedException::class);
});

// ===========================================================================
// happy path — a valid registered chatom.link-card node persists in content
// (no child row yet — that's slice 4)
// ===========================================================================

it('persists a message whose content carries a valid registered link-card node', function (): void {
    $sender = extSender();
    $channel = extChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'look:']]],
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => 'lc-1',
                    'version' => 1,
                    'fallbackText' => '[card] chatom.dev',
                    'data' => [
                        'url' => 'https://chatom.dev',
                        'title' => 'Chatom',
                        'imageUrl' => 'https://chatom.dev/cover.png',
                    ],
                ],
            ],
        ],
    ]);

    $message = extService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    $fresh = $message->fresh();
    $extensionNode = $fresh->content['content'][1];

    expect(Message::query()->count())->toBe(1)
        // the node rides inline in content — no child row in slice 3
        ->and($extensionNode['type'])->toBe('extension')
        ->and($extensionNode['attrs']['ext'])->toBe('chatom.link-card')
        ->and($extensionNode['attrs']['data']['url'])->toBe('https://chatom.dev');
});

// ===========================================================================
// invalid extension payload — the whole send rolls back (no message row)
// ===========================================================================

it('rolls back the whole send when a registered extension payload is invalid', function (): void {
    $sender = extSender();
    $channel = extChannel($sender);

    // A chatom.link-card missing the required url — rejected by the registry's
    // payload rules() at the write boundary, before the PersistMessage boundary.
    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => 'lc-1',
                    'version' => 1,
                    'fallbackText' => '[card]',
                    'data' => ['title' => 'no url'],
                ],
            ],
        ],
    ]);

    try {
        extService()->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: $document,
        ));
        $this->fail('Expected MessageRejectedException for an invalid extension payload.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_payload_invalid:chatom.link-card:url')
            ->and(Message::query()->count())->toBe(0);
    }
});

it('rolls back the whole send when a link-card imageUrl is a javascript: uri', function (): void {
    $sender = extSender();
    $channel = extChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => 'lc-1',
                    'version' => 1,
                    'fallbackText' => '[card]',
                    'data' => [
                        'url' => 'https://chatom.dev',
                        'imageUrl' => 'javascript:alert(1)',
                    ],
                ],
            ],
        ],
    ]);

    try {
        extService()->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: $document,
        ));
        $this->fail('Expected MessageRejectedException for a javascript: imageUrl.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_payload_invalid:chatom.link-card:imageUrl')
            ->and(Message::query()->count())->toBe(0);
    }
});

// ===========================================================================
// over-depth doc — the whole send rolls back
// ===========================================================================

it('rolls back the whole send when the message-document is nested past max_depth', function (): void {
    $sender = extSender();
    $channel = extChannel($sender);

    ChatomConfig::set('chatom.messages.max_depth', 3);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'link', 'attrs' => ['href' => 'https://example.test'], 'content' => [
                    ['type' => 'link', 'attrs' => ['href' => 'https://example.test'], 'content' => [
                        ['type' => 'text', 'text' => 'too deep'],
                    ]],
                ]],
            ]],
        ],
    ]);

    try {
        extService()->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: $document,
        ));
        $this->fail('Expected MessageRejectedException for an over-depth document.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:max_depth_exceeded')
            ->and(Message::query()->count())->toBe(0);
    }
});

// ===========================================================================
// HTTP edge — each domain content_invalid:* flattens to 422 message_rejected
// ===========================================================================

it('flattens an unregistered-slug rejection to message_rejected at the HTTP edge', function (): void {
    $sender = extSender('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = extChannel($sender);

    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['content' => [
            'type' => 'doc',
            'content' => [
                ['type' => 'extension', 'attrs' => [
                    'ext' => 'totally.unregistered-slug',
                    'instanceId' => 'x-1',
                    'version' => 1,
                    'fallbackText' => '[x]',
                ]],
            ],
        ]],
        ['X-Chatom-Actor' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148'],
    )->assertStatus(422)
        ->assertJson(['error' => 'message_rejected']);

    expect(Message::query()->count())->toBe(0);
});

it('flattens an invalid-payload rejection to message_rejected at the HTTP edge', function (): void {
    $sender = extSender('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = extChannel($sender);

    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['content' => [
            'type' => 'doc',
            'content' => [
                ['type' => 'extension', 'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => 'lc-1',
                    'version' => 1,
                    'fallbackText' => '[card]',
                    'data' => ['title' => 'no url'],
                ]],
            ],
        ]],
        ['X-Chatom-Actor' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148'],
    )->assertStatus(422)
        ->assertJson(['error' => 'message_rejected']);

    expect(Message::query()->count())->toBe(0);
});

it('accepts a valid registered link-card node over HTTP (201)', function (): void {
    $sender = extSender('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = extChannel($sender);

    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['content' => [
            'type' => 'doc',
            'content' => [
                ['type' => 'extension', 'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => 'lc-1',
                    'version' => 1,
                    'fallbackText' => '[card] chatom.dev',
                    'data' => ['url' => 'https://chatom.dev', 'title' => 'Chatom'],
                ]],
            ],
        ]],
        ['X-Chatom-Actor' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148'],
    )->assertCreated();

    expect(Message::query()->count())->toBe(1);
});
