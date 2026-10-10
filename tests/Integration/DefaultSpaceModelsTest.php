<?php

declare(strict_types=1);

use Chatom\Attachments\Enums\AttachmentType;
use Chatom\Attachments\Models\Attachment;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Pins\Models\Pin;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Drives the thin default-space Eloquent models against the real SQLite schema
 * built by the package migrations (loaded by the ServiceProvider). RefreshDatabase
 * applies them before each test, so every assertion exercises the actual key
 * strategy, casts, getTable() resolution and relations — never a stub.
 *
 * There is no real `users` table: every actor reference (actor_id / sender_id /
 * created_by / pinned_by) is a free-standing id with no FK, so the tests pass
 * arbitrary ids. FKs exist only between chatom tables.
 */
uses(RefreshDatabase::class);

/**
 * The public model is the abstract Spi base. Persistence goes through the
 * configured concrete class, which inherits the base table and key behaviour.
 */
function defaultSpaceInstance(string $model): Model
{
    $settings = app(StorageSettings::class);
    $configured = match ($model) {
        Channel::class => $settings->model('channel'),
        ChannelMember::class => $settings->model('member'),
        Message::class => $settings->model('message'),
        Reaction::class => $settings->model('reaction'),
        Pin::class => $settings->model('pin'),
        Mention::class => $settings->model('mention'),
        Attachment::class => $settings->model('attachment'),
        default => $model,
    };

    return new $configured;
}

/**
 * A persisted channel with the minimum required columns filled.
 */
function makeChannel(array $attributes = []): Channel
{
    return Channel::query()->create(array_merge([
        'type' => 'group',
        'created_by_type' => 'user', 'created_by_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
    ], $attributes));
}

/**
 * A persisted message inside the given channel.
 */
function makeMessage(Channel $channel, array $attributes = []): Message
{
    return Message::query()->create(array_merge([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user',
        'sender_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
    ], $attributes));
}

// ---------------------------------------------------------------------------
// PK strategy — default uuid7
// ---------------------------------------------------------------------------

it('generates a string uuid7 key on create under the default strategy', function (): void {
    $channel = makeChannel();

    expect($channel->getKey())->toBeString()
        ->and($channel->getKey())->not->toBeEmpty()
        ->and($channel->getKeyName())->toBe('id')
        // a v7 uuid is a 36-char dashed string
        ->and($channel->getKey())->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}$/');

    $message = makeMessage($channel);

    expect($message->getKey())->toBeString()->not->toBeEmpty();
});

it('marks the model non-incrementing with a string key type under uuid7', function (string $model): void {
    /** @var Model $instance */
    $instance = defaultSpaceInstance($model);

    expect($instance->getIncrementing())->toBeFalse()
        ->and($instance->getKeyType())->toBe('string');
})->with([
    Channel::class,
    ChannelMember::class,
    Message::class,
    Reaction::class,
    Attachment::class,
    Pin::class,
    Mention::class,
    OutboxMessage::class,
    WebhookEndpoint::class,
    WebhookDelivery::class,
]);

it('does not overwrite an explicitly supplied key', function (): void {
    $explicit = (string) Str::uuid7();

    $channel = Channel::query()->create([
        'id' => $explicit,
        'type' => 'group',
        'created_by_type' => 'user', 'created_by_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
    ]);

    expect($channel->getKey())->toBe($explicit);
});

// ---------------------------------------------------------------------------
// getTable() — every model reads config('chatom.table_names.*')
// ---------------------------------------------------------------------------

it('resolves getTable() from config for every model', function (string $model, string $configKey): void {
    /** @var Model $instance */
    $instance = defaultSpaceInstance($model);

    expect($instance->getTable())->toBe(app(SpaceDefinitions::class)->default()->table($configKey));
})->with([
    'channel' => [Channel::class, 'channels'],
    'member' => [ChannelMember::class, 'members'],
    'message' => [Message::class, 'messages'],
    'reaction' => [Reaction::class, 'reactions'],
    'attachment' => [Attachment::class, 'attachments'],
    'pin' => [Pin::class, 'pins'],
    'mention' => [Mention::class, 'mentions'],
    'outbox' => [OutboxMessage::class, 'outbox'],
    'webhook_endpoint' => [WebhookEndpoint::class, 'webhook_endpoints'],
    'webhook_delivery' => [WebhookDelivery::class, 'webhook_deliveries'],
]);

it('honours a config override of a table name', function (): void {
    ChatomConfig::set('chatom.table_names.channels', 'overridden_channels');

    expect(defaultSpaceInstance(Channel::class)->getTable())->toBe('overridden_channels');
});

// ---------------------------------------------------------------------------
// Enum casts — write enum, read enum instance; round-trips through the DB
// ---------------------------------------------------------------------------

it('casts ChannelMember.channel_role to the MemberRole enum', function (): void {
    $channel = makeChannel();

    $member = ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => '561b8f3e-7c53-29d3-ae01-2f1c09decfd0',
        'channel_role' => MemberRole::Moderator,
        'joined_at' => now(),
    ]);

    $member->refresh();

    expect($member->channel_role)->toBeInstanceOf(MemberRole::class)
        ->and($member->channel_role)->toBe(MemberRole::Moderator);
});

it('casts Message.type and Message.status to their enums', function (): void {
    $channel = makeChannel();

    $message = makeMessage($channel, [
        'type' => MessageType::System,
        'status' => MessageStatus::Delivered,
    ]);

    $message->refresh();

    expect($message->type)->toBeInstanceOf(MessageType::class)
        ->and($message->type)->toBe(MessageType::System)
        ->and($message->status)->toBeInstanceOf(MessageStatus::class)
        ->and($message->status)->toBe(MessageStatus::Delivered);
});

it('casts Attachment.type to the AttachmentType enum', function (): void {
    $channel = makeChannel();
    $message = makeMessage($channel);

    $attachment = Attachment::query()->create([
        'message_id' => $message->getKey(),
        'type' => AttachmentType::Image,
        'url' => 'https://example.test/a.png',
        'size_bytes' => 1024,
    ]);

    $attachment->refresh();

    expect($attachment->type)->toBeInstanceOf(AttachmentType::class)
        ->and($attachment->type)->toBe(AttachmentType::Image);
});

// ---------------------------------------------------------------------------
// JSON casts — array round-trip
// ---------------------------------------------------------------------------

it('round-trips the settings json array on Channel', function (): void {
    $channel = makeChannel(['settings' => ['theme' => 'dark', 'pinned' => [1, 2, 3]]]);

    $channel->refresh();

    expect($channel->settings)->toBe(['theme' => 'dark', 'pinned' => [1, 2, 3]]);
});

it('round-trips the reaction_summary json array on Message', function (): void {
    $channel = makeChannel();
    $message = makeMessage($channel, ['reaction_summary' => ['👍' => 4, '🔥' => 1]]);

    $message->refresh();

    expect($message->reaction_summary)->toBe(['👍' => 4, '🔥' => 1]);
});

it('round-trips the meta json array on Attachment', function (): void {
    $channel = makeChannel();
    $message = makeMessage($channel);

    $attachment = Attachment::query()->create([
        'message_id' => $message->getKey(),
        'type' => AttachmentType::Document,
        'url' => 'https://example.test/doc.pdf',
        'size_bytes' => 2048,
        'meta' => ['pages' => 12, 'ocr' => true],
    ]);

    $attachment->refresh();

    // MySQL JSON columns normalise object key order.
    expect($attachment->meta)->toEqual(['pages' => 12, 'ocr' => true]);
});

it('round-trips the payload json array on OutboxMessage and WebhookDelivery', function (): void {
    $outbox = OutboxMessage::query()->create(['space' => 'default',
        'event_id' => 'evt-1',
        'event' => 'message.sent',
        'payload' => ['a' => 1, 'nested' => ['b' => 2]],
        'available_at' => now(),
        'status' => 'pending',
    ]);

    $outbox->refresh();

    expect($outbox->payload)->toBe(['a' => 1, 'nested' => ['b' => 2]]);

    $endpoint = WebhookEndpoint::query()->create(['space' => 'default',
        'url' => 'https://hook.test/in',
        'events' => ['message.sent', 'message.edited'],
        'signing_secret' => 'whsec_EhtpqNICac+oUPeJMe/zsfzzzKGYKiLX/bERc0xl5eM=',
    ]);

    $delivery = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.sent',
        'payload' => ['id' => 'm-1'],
        'status' => 'queued',
    ]);

    $delivery->refresh();

    expect($delivery->payload)->toBe(['id' => 'm-1'])
        ->and($endpoint->fresh()->events)->toBe(['message.sent', 'message.edited']);
});

// ---------------------------------------------------------------------------
// Boolean casts
// ---------------------------------------------------------------------------

it('casts the boolean columns to real bools after a round-trip', function (): void {
    $channel = makeChannel(['frozen' => 1]);
    $channel->refresh();

    expect($channel->frozen)->toBeTrue();

    $message = makeMessage($channel, ['silent' => 1]);
    $message->refresh();

    expect($message->silent)->toBeTrue();

    $endpoint = WebhookEndpoint::query()->create(['space' => 'default',
        'url' => 'https://hook.test/in',
        'events' => [],
        'signing_secret' => 'whsec_EhtpqNICac+oUPeJMe/zsfzzzKGYKiLX/bERc0xl5eM=',
        'is_active' => 0,
    ]);
    $endpoint->refresh();

    expect($endpoint->is_active)->toBeFalse();

    $member = ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => 'f9692bb2-ba31-b444-c539-6e261b2b4586',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => 0,
    ]);
    $member->refresh();

    expect($member->notifications)->toBeFalse();
});

// ---------------------------------------------------------------------------
// Timestamp casts
// ---------------------------------------------------------------------------

it('casts datetime columns to Carbon instances', function (): void {
    $channel = makeChannel(['archived_at' => now(), 'last_message_at' => now()]);
    $channel->refresh();

    expect($channel->archived_at)->toBeInstanceOf(Carbon::class)
        ->and($channel->last_message_at)->toBeInstanceOf(Carbon::class)
        ->and($channel->created_at)->toBeInstanceOf(Carbon::class);
});

// ---------------------------------------------------------------------------
// HasExtraData — set array, persist, refresh, read; null-safe
// ---------------------------------------------------------------------------

it('persists and reads back the extra_data escape hatch', function (): void {
    $channel = makeChannel();

    $channel->extra_data = ['custom' => 'flag', 'count' => 5];
    $channel->save();
    $channel->refresh();

    expect($channel->extra_data['custom'])->toBe('flag')
        ->and($channel->extra_data['count'])->toBe(5)
        ->and($channel->extra_data->toArray())->toEqual(['custom' => 'flag', 'count' => 5]);
});

it('leaves extra_data null-safe when never set', function (): void {
    $channel = makeChannel();
    $channel->refresh();

    expect($channel->extra_data)->toBeNull();
});

it('round-trips extra_data on Message too', function (): void {
    $channel = makeChannel();
    $message = makeMessage($channel);

    $message->extra_data = ['flagged' => true];
    $message->save();
    $message->refresh();

    expect($message->extra_data['flagged'])->toBeTrue();
});

// ---------------------------------------------------------------------------
// Relations
// ---------------------------------------------------------------------------

it('resolves the Channel hasMany relations (members, messages, pins)', function (): void {
    $channel = makeChannel();

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
    ]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => '2a2a6eea-b75d-a7e4-9511-6eed614c74c9',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
    ]);

    $m1 = makeMessage($channel);
    makeMessage($channel);

    Pin::query()->create([
        'channel_id' => $channel->getKey(),
        'message_id' => $m1->getKey(),
        'pinned_by_type' => 'user',
        'pinned_by_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'pinned_at' => now(),
    ]);

    $channel->refresh();

    expect($channel->members)->toHaveCount(2)
        ->and($channel->members->first())->toBeInstanceOf(ChannelMember::class)
        ->and($channel->messages)->toHaveCount(2)
        ->and($channel->messages->first())->toBeInstanceOf(Message::class)
        ->and($channel->pins)->toHaveCount(1)
        ->and($channel->pins->first())->toBeInstanceOf(Pin::class);
});

it('resolves ChannelMember belongsTo channel', function (): void {
    $channel = makeChannel();

    $member = ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
    ]);

    expect($member->channel)->toBeInstanceOf(Channel::class)
        ->and($member->channel->getKey())->toBe($channel->getKey());
});

it('resolves Message belongsTo channel, hasMany reactions/attachments and the replyTo self-relation', function (): void {
    $channel = makeChannel();

    $root = makeMessage($channel);
    $reply = makeMessage($channel, ['reply_to_id' => $root->getKey()]);

    Reaction::query()->create([
        'message_id' => $root->getKey(),
        'actor_type' => 'user', 'actor_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'emoji' => '👍',
        'created_at' => now(),
    ]);

    Attachment::query()->create([
        'message_id' => $root->getKey(),
        'type' => AttachmentType::Image,
        'url' => 'https://example.test/a.png',
        'size_bytes' => 10,
    ]);

    $root->refresh();
    $reply->refresh();

    expect($root->channel)->toBeInstanceOf(Channel::class)
        ->and($root->channel->getKey())->toBe($channel->getKey())
        ->and($root->reactions)->toHaveCount(1)
        ->and($root->reactions->first())->toBeInstanceOf(Reaction::class)
        ->and($root->attachments)->toHaveCount(1)
        ->and($root->attachments->first())->toBeInstanceOf(Attachment::class)
        ->and($reply->replyTo)->toBeInstanceOf(Message::class)
        ->and($reply->replyTo->getKey())->toBe($root->getKey());
});

it('resolves Pin belongsTo channel and message', function (): void {
    $channel = makeChannel();
    $message = makeMessage($channel);

    $pin = Pin::query()->create([
        'channel_id' => $channel->getKey(),
        'message_id' => $message->getKey(),
        'pinned_by_type' => 'user',
        'pinned_by_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'pinned_at' => now(),
    ]);

    expect($pin->channel)->toBeInstanceOf(Channel::class)
        ->and($pin->channel->getKey())->toBe($channel->getKey())
        ->and($pin->message)->toBeInstanceOf(Message::class)
        ->and($pin->message->getKey())->toBe($message->getKey());
});

it('resolves the webhook endpoint/delivery relations', function (): void {
    $endpoint = WebhookEndpoint::query()->create(['space' => 'default',
        'url' => 'https://hook.test/in',
        'events' => ['message.sent'],
        'signing_secret' => 'whsec_EhtpqNICac+oUPeJMe/zsfzzzKGYKiLX/bERc0xl5eM=',
    ]);

    $delivery = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.sent',
        'payload' => ['id' => 'm-1'],
        'status' => 'queued',
    ]);

    $endpoint->refresh();

    expect($delivery->endpoint)->toBeInstanceOf(WebhookEndpoint::class)
        ->and($delivery->endpoint->getKey())->toBe($endpoint->getKey())
        ->and($endpoint->deliveries)->toHaveCount(1)
        ->and($endpoint->deliveries->first())->toBeInstanceOf(WebhookDelivery::class);
});

// ---------------------------------------------------------------------------
// Model-map swappability
// ---------------------------------------------------------------------------

it('resolves Channel::messages() through the config model map', function (): void {
    // Real consumer D3 scenario: the shipped Message model is non-final, so a
    // consumer can extend-and-swap it. The subclass inherits getTable() and the
    // chatom key concern from Message — no duplication needed. Binding it into the
    // map proves Channel::messages() resolves the related class via
    // Config::model('message'), not a hardcoded ::class.
    ChatomConfig::set('chatom.models.message', CustomChatomMessage::class);

    $channel = makeChannel();

    CustomChatomMessage::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
    ]);

    $channel->refresh();

    expect($channel->messages)->toHaveCount(1)
        ->and($channel->messages->first())->toBeInstanceOf(CustomChatomMessage::class);
});

/**
 * Consumer subclass bound into the message map slot for the D3 extend-and-swap
 * test. A real subclass of the shipped Message model — table, key strategy, casts
 * and relations are all inherited.
 */
class CustomChatomMessage extends Message {}

// ---------------------------------------------------------------------------
// Timestamps nuance — disabled created_at/updated_at must not be written
// ---------------------------------------------------------------------------

it('creates a Reaction without an updated_at column', function (): void {
    $channel = makeChannel();
    $message = makeMessage($channel);

    $reaction = Reaction::query()->create([
        'message_id' => $message->getKey(),
        'actor_type' => 'user', 'actor_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'emoji' => '🔥',
        'created_at' => now(),
    ]);

    expect($reaction->exists)->toBeTrue()
        ->and(Reaction::UPDATED_AT)->toBeNull()
        ->and($reaction->created_at)->toBeInstanceOf(Carbon::class);
});

it('creates a Mention without an updated_at column', function (): void {
    $channel = makeChannel();
    $message = makeMessage($channel);

    $mention = Mention::query()->create([
        'message_id' => $message->getKey(),
        'actor_type' => 'user', 'actor_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'created_at' => now(),
    ]);

    expect($mention->exists)->toBeTrue()
        ->and(Mention::UPDATED_AT)->toBeNull();
});

it('creates a Pin without created_at/updated_at columns', function (): void {
    $channel = makeChannel();
    $message = makeMessage($channel);

    $pin = Pin::query()->create([
        'channel_id' => $channel->getKey(),
        'message_id' => $message->getKey(),
        'pinned_by_type' => 'user',
        'pinned_by_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'pinned_at' => now(),
    ]);

    expect($pin->exists)->toBeTrue()
        ->and(Pin::CREATED_AT)->toBeNull()
        ->and(Pin::UPDATED_AT)->toBeNull()
        ->and($pin->pinned_at)->toBeInstanceOf(Carbon::class);
});
