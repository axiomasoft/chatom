<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Enums\AttachmentType;
use Chatom\Attachments\Exceptions\AttachmentTooLargeException;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\SendMessageData;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Exceptions\RateLimitExceededException;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\DefaultChatPanel;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Chatom\Testkit\StagedAttachment;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Proves the per-panel settings layer (panel ?? global config) is honoured by the
 * three wired pipes — NormalizeContent (messages.max_length), ValidateAttachments
 * (attachments.max_size / allowed_types) and EnforceRateLimit (slow_mode). Each
 * case registers a panel carrying a setting() override and sends with that panel,
 * plus a parity case proving an un-overridden panel still uses the global/type
 * value. The panels carry no table prefix, so they resolve to the default
 * chatom_* schema RefreshDatabase already built.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('chatom.drivers.broadcast', 'null');
});

function settingsSender(string|int $id = '7c50b789-5b09-66ab-108e-280496a9c171', string $name = 'Bob'): Chatable
{
    return new class($id, $name) implements Chatable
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
 * Register a fresh PanelRegistry with the default panel plus the given custom
 * panel(s) into the container, so all pipes resolve them from the singleton.
 */
function registerSettingsPanels(Panel ...$panels): void
{
    $registry = new PanelRegistry;
    $registry->register((new DefaultChatPanel)->resolve());

    foreach ($panels as $panel) {
        $registry->register($panel);
    }

    app()->instance(PanelRegistry::class, $registry);
}

/**
 * A channel + active membership for the sender on the default-panel schema.
 */
function settingsChannelWithMember(Chatable $sender, string $type = 'messaging'): Channel
{
    $channel = Channel::query()->create([
        'type' => $type,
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

function sendBody(Chatable $sender, Channel $channel, string $body, string $panel): Message
{
    return app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: $body,
        panel: $panel,
    ));
}

// ===========================================================================
// A. NormalizeContent — messages.max_length panel override
// ===========================================================================

it('rejects a body over the panel messages.max_length override', function (): void {
    registerSettingsPanels(
        (new Panel)->id('short')->channelType('messaging')->setting('messages.max_length', 10),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $reject = null;

    try {
        sendBody($sender, $channel, body: str_repeat('a', 11), panel: 'short');
    } catch (MessageRejectedException $e) {
        $reject = $e;
    }

    expect($reject)->not->toBeNull()
        ->and($reject->reason())->toBe('message_too_long')
        ->and(Message::query()->count())->toBe(0);
});

it('accepts a body exactly at the panel messages.max_length override (boundary)', function (): void {
    registerSettingsPanels(
        (new Panel)->id('short')->channelType('messaging')->setting('messages.max_length', 10),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $message = sendBody($sender, $channel, body: str_repeat('a', 10), panel: 'short');

    expect($message->status)->toBe(MessageStatus::Sent)
        ->and($message->body)->toBe(str_repeat('a', 10))
        ->and(Message::query()->count())->toBe(1);
});

it('uses the global messages.max_length for a panel with no override (parity)', function (): void {
    // The 'plain' panel sets no override; the global limit is lowered to 5, so a
    // 6-char body must be rejected by the GLOBAL value, not a panel one.
    config()->set('chatom.messages.max_length', 5);

    registerSettingsPanels(
        (new Panel)->id('plain')->channelType('messaging'),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $reject = null;

    try {
        sendBody($sender, $channel, body: 'sixsix', panel: 'plain');
    } catch (MessageRejectedException $e) {
        $reject = $e;
    }

    expect($reject)->not->toBeNull()
        ->and($reject->reason())->toBe('message_too_long')
        ->and(Message::query()->count())->toBe(0);
});

// ===========================================================================
// B. ValidateAttachments — attachments.max_size panel override
// ===========================================================================

it('rejects an attachment over the panel attachments.max_size override', function (): void {
    // Global default is generous (25 MiB); the panel tightens it to 1024 bytes.
    registerSettingsPanels(
        (new Panel)->id('tiny')->channelType('messaging')->setting('attachments.max_size', ['default' => 1024]),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $reject = null;

    try {
        app(MessageService::class)->send(new SendMessageData(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: 'see attachment',
            panel: 'tiny',
            contributions: ['attachments' => [
                new AttachmentData(type: AttachmentType::Image, url: 'https://e.test/big.png', sizeBytes: 2048),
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

it('accepts an attachment at or under the panel attachments.max_size override (boundary)', function (): void {
    registerSettingsPanels(
        (new Panel)->id('tiny')->channelType('messaging')->setting('attachments.max_size', ['default' => 1024]),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $message = app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'see attachment',
        panel: 'tiny',
        contributions: ['attachments' => [
            StagedAttachment::forSend(new AttachmentData(type: AttachmentType::Image, url: 'https://e.test/ok.png', sizeBytes: 1024), $sender, $channel, 'tiny'),
        ]],
    ));

    expect($message->status)->toBe(MessageStatus::Sent)
        ->and(Message::query()->count())->toBe(1);
});

it('uses the global attachments.max_size for a panel with no override (parity)', function (): void {
    config()->set('chatom-attachments.max_size', ['default' => 512]);

    registerSettingsPanels(
        (new Panel)->id('plain')->channelType('messaging'),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $reject = null;

    try {
        app(MessageService::class)->send(new SendMessageData(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: 'see attachment',
            panel: 'plain',
            contributions: ['attachments' => [
                new AttachmentData(type: AttachmentType::Image, url: 'https://e.test/big.png', sizeBytes: 1024),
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
// C. ValidateAttachments — attachments.allowed_types panel override
// ===========================================================================

it('rejects a type outside the panel attachments.allowed_types allow-list', function (): void {
    // The panel narrows the allow-list to images only; a document is disallowed.
    registerSettingsPanels(
        (new Panel)->id('images-only')
            ->channelType('messaging')
            ->setting('attachments.allowed_types', [AttachmentType::Image->value]),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $reject = null;

    try {
        app(MessageService::class)->send(new SendMessageData(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: 'see attachment',
            panel: 'images-only',
            contributions: ['attachments' => [
                new AttachmentData(type: AttachmentType::Document, url: 'https://e.test/file.pdf', sizeBytes: 10),
            ]],
        ));
    } catch (MessageRejectedException $e) {
        $reject = $e;
    }

    expect($reject)->not->toBeNull()
        ->and($reject->reason())->toBe('attachment_type_not_allowed')
        ->and(Message::query()->count())->toBe(0);
});

it('accepts a type inside the panel attachments.allowed_types allow-list', function (): void {
    registerSettingsPanels(
        (new Panel)->id('images-only')
            ->channelType('messaging')
            ->setting('attachments.allowed_types', [AttachmentType::Image->value]),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $message = app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'see attachment',
        panel: 'images-only',
        contributions: ['attachments' => [
            StagedAttachment::forSend(new AttachmentData(type: AttachmentType::Image, url: 'https://e.test/ok.png', sizeBytes: 10), $sender, $channel, 'images-only'),
        ]],
    ));

    expect($message->status)->toBe(MessageStatus::Sent)
        ->and(Message::query()->count())->toBe(1);
});

// ===========================================================================
// D. EnforceRateLimit — slow_mode panel override
// ===========================================================================

it('enforces a panel slow_mode override even when the channel type has slowModeSeconds = 0', function (): void {
    // 'messaging' ships with slow_mode_seconds = 0 (no rate limit). The panel
    // override imposes a 60s cooldown, so a second immediate send is rejected.
    registerSettingsPanels(
        (new Panel)->id('cooled')->channelType('messaging')->setting('slow_mode', 60),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $first = sendBody($sender, $channel, body: 'first', panel: 'cooled');
    expect($first->exists)->toBeTrue();

    $reject = null;

    try {
        sendBody($sender, $channel, body: 'too soon', panel: 'cooled');
    } catch (RateLimitExceededException $e) {
        $reject = $e;
    }

    expect($reject)->not->toBeNull()
        ->and($reject->retryAfter())->toBeGreaterThan(0)
        // Only the first message made it through.
        ->and(Message::query()->count())->toBe(1);
});

it('does not rate-limit a panel with no slow_mode override when the type allows it (parity)', function (): void {
    // 'messaging' has slow_mode_seconds = 0 and the panel adds no override, so two
    // immediate sends both succeed — proof the type value (0) governs, not a panel one.
    registerSettingsPanels(
        (new Panel)->id('plain')->channelType('messaging'),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    sendBody($sender, $channel, body: 'first', panel: 'plain');
    sendBody($sender, $channel, body: 'second', panel: 'plain');

    expect(Message::query()->count())->toBe(2);
});

it('falls back to the channel type slowModeSeconds for a panel with no slow_mode override (parity)', function (): void {
    // A custom type with slow_mode_seconds = 5 and a panel WITHOUT a slow_mode
    // override: the type value must still rate-limit the second immediate send.
    $registry = ChannelTypeRegistry::fromConfig(config('chatom.channel_types', []));
    $registry->register(type: 'cooldown-type', definition: ChannelTypeDefinition::fromArray([
        'slow_mode_seconds' => 5,
        'grants' => ['member' => ['send_message']],
    ]));
    app()->instance(ChannelTypeRegistry::class, $registry);

    registerSettingsPanels(
        (new Panel)->id('typed')->channelType('cooldown-type'),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender, type: 'cooldown-type');

    sendBody($sender, $channel, body: 'first', panel: 'typed');

    $reject = null;

    try {
        sendBody($sender, $channel, body: 'too soon', panel: 'typed');
    } catch (RateLimitExceededException $e) {
        $reject = $e;
    }

    expect($reject)->not->toBeNull()
        ->and(Message::query()->count())->toBe(1);
});

it('keeps an idempotent retry (same client_message_id) passing through panel slow_mode untouched', function (): void {
    // Existing F7 behaviour must survive the slow_mode panel override: a retry of an
    // already-persisted client_message_id is NOT a new attempt, so the panel cooldown
    // must NOT reject it — PersistMessage short-circuits to the original row.
    registerSettingsPanels(
        (new Panel)->id('cooled')->channelType('messaging')->setting('slow_mode', 60),
    );

    $sender = settingsSender();
    $channel = settingsChannelWithMember($sender);

    $payload = [
        'channelId' => (string) $channel->getKey(),
        'sender' => $sender,
        'body' => 'retry me',
        'panel' => 'cooled',
        'clientMessageId' => 'cmid-slowmode',
    ];

    $first = app(MessageService::class)->send(new SendMessageData(...$payload));
    $second = app(MessageService::class)->send(new SendMessageData(...$payload));

    expect($second->getKey())->toBe($first->getKey())
        ->and(Message::query()->count())->toBe(1);
});
