<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Enums\AttachmentType;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\ExtensionTypeDefinition;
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
use Chatom\Testkit\StagedAttachment;
use Chatom\VoiceMessage\Data\VoiceMessageData;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/**
 * Pins the config-path registration of the chatom.voice-message definition (voice slice 1):
 * VoiceMessageServiceProvider PUSHES its scalar/FQCN config block into chatom.nodes in
 * register(), and the lazily-built ExtensionRegistry hydrates it via
 * extensionTypeFixture — so the slug resolves from the registry EXACTLY
 * like the built-in chatom.image (render-only, storage:attachment, no child table),
 * WITHOUT clobbering the in-core presets.
 *
 * It then proves the document write path accepts a chatom.voice-message BLOCK node: the
 * DocumentValidator validates it, and MessageService persists a message carrying the
 * node — read back intact from content — that references a Voice attachment by index.
 * Mirrors PollDefinitionRegistrationTest + SendExtensionContentTest conventions.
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

            return $id === null || $id === '' ? null : voiceSender($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return voiceSender($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
});

function voiceSender(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a'): Actor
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

function voiceChannel(Actor $sender): Channel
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

function voiceService(): MessageService
{
    return app(MessageService::class);
}

// ===========================================================================
// 1. registry resolution — the slug hydrates from the config path
// ===========================================================================

it('resolves the chatom.voice-message definition from the registry via the config path', function (): void {
    $registry = app(ExtensionRegistry::class);

    expect($registry->has('chatom.voice-message'))->toBeTrue();

    $definition = $registry->get('chatom.voice-message');

    // The hydrated definition is the render-only, attachment-backed, snapshot-policy
    // block the package declared — the audio analogue of chatom.image.
    expect($definition)->toBeInstanceOf(ExtensionTypeDefinition::class)
        ->and($definition->slug)->toBe('chatom.voice-message')
        ->and($definition->interactive)->toBeFalse()
        ->and($definition->payload)->toBe(VoiceMessageData::class)
        ->and($definition->handler)->toBeNull()
        ->and($definition->model)->toBeNull()
        ->and($definition->storage)->toBe(ExtensionTypeDefinition::STORAGE_ATTACHMENT)
        ->and($definition->referencePolicy)->toBe(ExtensionTypeDefinition::POLICY_SNAPSHOT)
        ->and($definition->nodeKind)->toBe(ExtensionTypeDefinition::NODE_BLOCK);
});

it('shapes chatom.voice-message as a render-only attachment-backed kind using no child table', function (): void {
    $definition = app(ExtensionRegistry::class)->get('chatom.voice-message');

    expect($definition->hasPayload())->toBeTrue()
        ->and($definition->usesChildTable())->toBeFalse();
});

it('pushes the voice definition into chatom.nodes config without clobbering presets', function (): void {
    // The provider PUSHED chatom.voice-message into the config map (the cache-safe path). The
    // slug contains a dot, so it is a LITERAL array key — read it directly, not via
    // config() dot-notation traversal.
    $nodes = config('chatom.nodes');

    expect($nodes)->toHaveKey('chatom.voice-message')
        ->and($nodes['chatom.voice-message'])->toBe(VoiceMessageServiceProvider::definition());

    // Config layering is preserved: the two in-core render-only presets still resolve.
    $registry = app(ExtensionRegistry::class);

    expect($registry->has('chatom.image'))->toBeTrue()
        ->and($registry->has('chatom.link-card'))->toBeTrue();
});

it('lets a host app pre-declaring chatom.voice-message win over the package default', function (): void {
    // An app that declares chatom.voice-message in its OWN config keeps its block — the
    // provider skips the push when the slug is already present (explicit override wins).
    $override = [
        'version' => 9,
        'payload' => VoiceMessageData::class,
        'interactive' => false,
        'storage' => ExtensionTypeDefinition::STORAGE_ATTACHMENT,
        'reference_policy' => ExtensionTypeDefinition::POLICY_SNAPSHOT,
        'node_kind' => ExtensionTypeDefinition::NODE_BLOCK,
    ];

    ChatomConfig::set('chatom.nodes', ['chatom.voice-message' => $override]);

    // Re-run the provider's registration against the now-populated config map.
    (new VoiceMessageServiceProvider(app()))->register();

    $nodes = config('chatom.nodes');

    expect($nodes['chatom.voice-message'])->toBe($override)
        ->and($nodes['chatom.voice-message']['version'])->toBe(9);
});

// ===========================================================================
// 2. document validator — the allowlist ACCEPTS a chatom.voice-message block node
// ===========================================================================

it('accepts a chatom.voice-message block node through the registry-aware DocumentValidator', function (): void {
    $validator = new DocumentValidator(nodes: app(ExtensionRegistry::class), limits: app(MessageLimits::class));

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => VoiceMessageServiceProvider::SLUG,
                    'instanceId' => 'voice-1',
                    'version' => 1,
                    'fallbackText' => '[voice message]',
                    'data' => ['attachmentIndex' => 0],
                ],
            ],
        ],
    ]);

    // A registered, well-formed voice node validates cleanly (no throw).
    $validator->validate(document: $document);

    expect(true)->toBeTrue();
});

it('rejects a chatom.voice-message node whose attachmentIndex is negative', function (): void {
    $validator = new DocumentValidator(nodes: app(ExtensionRegistry::class), limits: app(MessageLimits::class));

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => VoiceMessageServiceProvider::SLUG,
                    'instanceId' => 'voice-1',
                    'version' => 1,
                    'fallbackText' => '[voice message]',
                    'data' => ['attachmentIndex' => -1],
                ],
            ],
        ],
    ]);

    expect(fn () => $validator->validate(document: $document))
        ->toThrow(MessageRejectedException::class);
});

// ===========================================================================
// 3. send round-trip — a message carrying a chatom.voice-message node persists and reads
//    back with the node intact, referencing a Voice attachment by index
// ===========================================================================

it('persists a message whose content carries a valid chatom.voice-message node and reads it back intact', function (): void {
    $sender = voiceSender();
    $channel = voiceChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => VoiceMessageServiceProvider::SLUG,
                    'instanceId' => 'voice-1',
                    'version' => 1,
                    'fallbackText' => '[voice message]',
                    'data' => ['attachmentIndex' => 0],
                ],
            ],
        ],
    ]);

    $message = voiceService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
        contributions: ['attachments' => [
            StagedAttachment::forSend(new AttachmentData(
                type: AttachmentType::Voice,
                url: 'https://example.test/note.ogg',
                sizeBytes: 4096,
                name: 'note.ogg',
                meta: ['duration_ms' => 18342],
            ), $sender, $channel),
        ]],
    ));

    $fresh = $message->fresh();
    $node = $fresh->content['content'][0];

    expect(Message::query()->count())->toBe(1)
        // the voice node rides inline in content (storage:attachment — no child row)
        ->and($node['type'])->toBe('extension')
        ->and($node['attrs']['ext'])->toBe('chatom.voice-message')
        ->and($node['attrs']['data']['attachmentIndex'])->toBe(0);
});

it('accepts a valid chatom.voice-message node over HTTP (201)', function (): void {
    $sender = voiceSender('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = voiceChannel($sender);

    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['content' => [
            'type' => 'doc',
            'content' => [
                ['type' => 'extension', 'attrs' => [
                    'ext' => 'chatom.voice-message',
                    'instanceId' => 'voice-1',
                    'version' => 1,
                    'fallbackText' => '[voice message]',
                    'data' => ['attachmentIndex' => 0],
                ]],
            ],
        ]],
        ['X-Chatom-Actor' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148'],
    )->assertCreated();

    expect(Message::query()->count())->toBe(1);
});
