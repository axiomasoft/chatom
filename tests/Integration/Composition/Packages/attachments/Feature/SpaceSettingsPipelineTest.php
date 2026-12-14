<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Exceptions\AttachmentTooLargeException;
use Chatom\Attachments\Testing\StagedAttachment;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Exceptions\RateLimitExceededException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Storage\Enums\MediaKind;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Proves the per-space settings layer (space ?? global config) is honoured by the
 * three wired pipes — NormalizeContent (messages.max_length), ValidateAttachments
 * (attachments.max_size / allowed_types) and EnforceRateLimit (slow_mode). Each
 * case registers a space carrying a setting() override and sends with that space,
 * plus a parity case proving an un-overridden space still uses the global/type
 * value. The spaces carry no table prefix, so they resolve to the default
 * chatom_* schema RefreshDatabase already built.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

function settingsSender(string|int $id = '7c50b789-5b09-66ab-108e-280496a9c171', string $name = 'Bob'): Actor
{
    return new class($id, $name) implements Actor
    {
        public function __construct(
            private readonly string|int $id,
            private readonly string $name,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return $this->name;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * Register a fresh SpaceRegistry with the default space plus the given custom
 * space(s) into the container, so all pipes resolve them from the singleton.
 */
function registerSettingsSpaces(Space ...$spaces): void
{
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new DefaultSpaceProvider)->space(new Space));

    foreach ($spaces as $space) {
        $registry = spaceRegistryFixture($registry, $space);
    }

    app()->instance(SpaceRegistry::class, $registry);
}

/**
 * A channel + active membership for the sender on the default-space schema.
 */
function settingsChannelWithMember(Actor $sender, string $type = 'messaging'): Channel
{
    $channel = Channel::query()->create([
        'type' => $type,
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

function sendBody(Actor $sender, Channel $channel, string $body, string $space): Message
{
    return app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: $body,
        space: $space,
    ));
}

// ===========================================================================
// A. NormalizeContent — messages.max_length space override
// ===========================================================================

it('rejects a body over the space messages.max_length override', function (): void {
    registerSettingsSpaces(
        (new Space)->id('short')->tablePrefix('chatom')->channelType('messaging')->setting('messages.max_length', 10),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $reject = null;

    try {
        sendBody($sender, $channel, body: str_repeat('a', 11), space: 'short');
    } catch (MessageRejectedException $e) {
        $reject = $e;
    }

    expect($reject)->not->toBeNull()
        ->and($reject->reason()->code())->toBe('message_too_long')
        ->and(Message::query()->count())->toBe(0);
});

it('accepts a body exactly at the space messages.max_length override (boundary)', function (): void {
    registerSettingsSpaces(
        (new Space)->id('short')->tablePrefix('chatom')->channelType('messaging')->setting('messages.max_length', 10),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $message = sendBody($sender, $channel, body: str_repeat('a', 10), space: 'short');

    expect($message->status)->toBe(MessageStatus::Sent)
        ->and($message->body)->toBe(str_repeat('a', 10))
        ->and(Message::query()->count())->toBe(1);
});

it('uses the global messages.max_length for a space with no override (parity)', function (): void {
    // The 'plain' space sets no override; the global limit is lowered to 5, so a
    // 6-char body must be rejected by the GLOBAL value, not a space one.
    ChatomConfig::set('chatom.messages.max_length', 5);

    registerSettingsSpaces(
        (new Space)->id('plain')->tablePrefix('chatom')->channelType('messaging'),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $reject = null;

    try {
        sendBody($sender, $channel, body: 'sixsix', space: 'plain');
    } catch (MessageRejectedException $e) {
        $reject = $e;
    }

    expect($reject)->not->toBeNull()
        ->and($reject->reason()->code())->toBe('message_too_long')
        ->and(Message::query()->count())->toBe(0);
});

// ===========================================================================
// B. ValidateAttachments — attachments.max_size space override
// ===========================================================================

it('rejects an attachment over the space attachments.max_size override', function (): void {
    // Global default is generous (25 MiB); the space tightens it to 1024 bytes.
    registerSettingsSpaces(
        (new Space)->id('tiny')->tablePrefix('chatom')->channelType('messaging')->setting('attachments.max_size', ['default' => 1024]),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $reject = null;

    try {
        app(MessageService::class)->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: 'see attachment',
            space: 'tiny',
            contributions: ['attachments' => [
                new AttachmentData(type: MediaKind::Image, url: 'https://e.test/big.png', sizeBytes: 2048),
            ]],
        ));
    } catch (AttachmentTooLargeException $e) {
        $reject = $e;
    }

    expect($reject)->not->toBeNull()
        ->and($reject->maxBytes())->toBe(1024)
        ->and($reject->actualBytes())->toBe(2048)
        ->and(Message::query()->count())->toBe(0);
});

it('accepts an attachment at or under the space attachments.max_size override (boundary)', function (): void {
    registerSettingsSpaces(
        (new Space)->id('tiny')->tablePrefix('chatom')->channelType('messaging')->setting('attachments.max_size', ['default' => 1024]),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'see attachment',
        space: 'tiny',
        contributions: ['attachments' => [
            StagedAttachment::forChannel(new AttachmentData(type: MediaKind::Image, url: 'https://e.test/ok.png', sizeBytes: 1024), $sender, ChannelId::from((string) $channel->getKey()), 'tiny'),
        ]],
    ));

    expect($message->status)->toBe(MessageStatus::Sent)
        ->and(Message::query()->count())->toBe(1);
});

it('uses the global attachments.max_size for a space with no override (parity)', function (): void {
    ChatomConfig::set('chatom-attachments.max_size', ['default' => 512]);

    registerSettingsSpaces(
        (new Space)->id('plain')->tablePrefix('chatom')->channelType('messaging'),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $reject = null;

    try {
        app(MessageService::class)->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: 'see attachment',
            space: 'plain',
            contributions: ['attachments' => [
                new AttachmentData(type: MediaKind::Image, url: 'https://e.test/big.png', sizeBytes: 1024),
            ]],
        ));
    } catch (AttachmentTooLargeException $e) {
        $reject = $e;
    }

    expect($reject)->not->toBeNull()
        ->and($reject->maxBytes())->toBe(512)
        ->and(Message::query()->count())->toBe(0);
});

// ===========================================================================
// C. ValidateAttachments — attachments.allowed_types space override
// ===========================================================================

it('rejects a type outside the space attachments.allowed_types allow-list', function (): void {
    // The space narrows the allow-list to images only; a document is disallowed.
    registerSettingsSpaces(
        (new Space)->id('images-only')->tablePrefix('chatom')
            ->channelType('messaging')
            ->setting('attachments.allowed_types', [MediaKind::Image->value]),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $reject = null;

    try {
        app(MessageService::class)->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: 'see attachment',
            space: 'images-only',
            contributions: ['attachments' => [
                new AttachmentData(type: MediaKind::Document, url: 'https://e.test/file.pdf', sizeBytes: 10),
            ]],
        ));
    } catch (MessageRejectedException $e) {
        $reject = $e;
    }

    expect($reject)->not->toBeNull()
        ->and($reject->reason()->code())->toBe('attachment_type_not_allowed')
        ->and(Message::query()->count())->toBe(0);
});

it('accepts a type inside the space attachments.allowed_types allow-list', function (): void {
    registerSettingsSpaces(
        (new Space)->id('images-only')->tablePrefix('chatom')
            ->channelType('messaging')
            ->setting('attachments.allowed_types', [MediaKind::Image->value]),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'see attachment',
        space: 'images-only',
        contributions: ['attachments' => [
            StagedAttachment::forChannel(new AttachmentData(type: MediaKind::Image, url: 'https://e.test/ok.png', sizeBytes: 10), $sender, ChannelId::from((string) $channel->getKey()), 'images-only'),
        ]],
    ));

    expect($message->status)->toBe(MessageStatus::Sent)
        ->and(Message::query()->count())->toBe(1);
});

// ===========================================================================
// D. EnforceRateLimit — slow_mode space override
// ===========================================================================

it('enforces a space slow_mode override even when the channel type has slowModeSeconds = 0', function (): void {
    // 'messaging' ships with slow_mode_seconds = 0 (no rate limit). The space
    // override imposes a 60s cooldown, so a second immediate send is rejected.
    registerSettingsSpaces(
        (new Space)->id('cooled')->tablePrefix('chatom')->channelType('messaging')->setting('slow_mode', 60),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $first = sendBody($sender, $channel, body: 'first', space: 'cooled');
    expect($first->exists)->toBeTrue();

    $reject = null;

    try {
        sendBody($sender, $channel, body: 'too soon', space: 'cooled');
    } catch (RateLimitExceededException $e) {
        $reject = $e;
    }

    expect($reject)->not->toBeNull()
        ->and($reject->retryAfter())->toBeGreaterThan(0)
        // Only the first message made it through.
        ->and(Message::query()->count())->toBe(1);
});

it('does not rate-limit a space with no slow_mode override when the type allows it (parity)', function (): void {
    // 'messaging' has slow_mode_seconds = 0 and the space adds no override, so two
    // immediate sends both succeed — proof the type value (0) governs, not a space one.
    registerSettingsSpaces(
        (new Space)->id('plain')->tablePrefix('chatom')->channelType('messaging'),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    sendBody($sender, $channel, body: 'first', space: 'plain');
    sendBody($sender, $channel, body: 'second', space: 'plain');

    expect(Message::query()->count())->toBe(2);
});

it('falls back to the channel type slowModeSeconds for a space with no slow_mode override (parity)', function (): void {
    // A custom type with slow_mode_seconds = 5 and a space WITHOUT a slow_mode
    // override: the type value must still rate-limit the second immediate send.
    $registry = channelTypesFixture(config('chatom.channel_types', []));
    $registry = channelTypeRegistryFixture($registry, 'cooldown-type', channelTypeFixture([
        'slow_mode_seconds' => 5,
        'grants' => ['member' => ['send_message']],
    ]));
    app()->instance(ChannelTypeRegistry::class, $registry);

    registerSettingsSpaces(
        (new Space)->id('typed')->tablePrefix('chatom')->channelType('cooldown-type'),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender, type: 'cooldown-type');

    sendBody($sender, $channel, body: 'first', space: 'typed');

    $reject = null;

    try {
        sendBody($sender, $channel, body: 'too soon', space: 'typed');
    } catch (RateLimitExceededException $e) {
        $reject = $e;
    }

    expect($reject)->not->toBeNull()
        ->and(Message::query()->count())->toBe(1);
});

it('keeps an idempotent retry (same client_message_id) passing through space slow_mode untouched', function (): void {
    // Existing idempotent-retry behaviour must survive the slow_mode space override: a retry of an
    // already-persisted client_message_id is NOT a new attempt, so the space cooldown
    // must NOT reject it — PersistMessage short-circuits to the original row.
    registerSettingsSpaces(
        (new Space)->id('cooled')->tablePrefix('chatom')->channelType('messaging')->setting('slow_mode', 60),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $payload = [
        'channelId' => (string) $channel->getKey(),
        'sender' => $sender,
        'body' => 'retry me',
        'space' => 'cooled',
        'clientMessageId' => 'cmid-slowmode',
    ];

    $first = app(MessageService::class)->send(new SendMessageInput(...$payload));
    $second = app(MessageService::class)->send(new SendMessageInput(...$payload));

    expect($second->getKey())->toBe($first->getKey())
        ->and(Message::query()->count())->toBe(1);
});
