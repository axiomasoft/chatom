<?php

declare(strict_types=1);

use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;

/**
 * Proves the config-driven key (D6/D13): under chatom.ids.default = 'bigint' the
 * default-space models keep Eloquent's auto-increment integer key instead of the
 * uuid7 string key exercised by DefaultSpaceModelsTest.
 *
 * RefreshDatabase is intentionally absent (mirrors AltIdStrategyMigrationsTest):
 * the override must land BEFORE the migration builds the integer-typed key
 * column, and migrate:fresh must run outside the trait's wrapping transaction.
 * The strategy is read at runtime by HasChatomKey::initializeHasChatomKey and by
 * the immutable schema step at build time, so the override must precede both the model
 * instantiation and the migration.
 */
beforeEach(function (): void {
    ChatomConfig::set('chatom.ids.default', 'bigint');

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
});

/**
 * Without RefreshDatabase, migrate:fresh here is a REAL, uncommitted-by-transaction
 * schema change — it outlives this test file unless undone. Restore the default
 * (uuid7) schema so a sibling test file relying on RefreshDatabase's "already
 * migrated" cache doesn't silently inherit bigint-typed columns.
 */
afterEach(function (): void {
    ChatomConfig::set('chatom.ids.default', 'uuid7');

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
});

it('keeps an auto-incrementing integer key on the models under bigint', function (): void {
    foreach ([Channel::class, Message::class] as $model) {
        $configured = $model === Channel::class
            ? app(StorageSettings::class)->model('channel')
            : app(StorageSettings::class)->model('message');
        /** @var Model $instance */
        $instance = new $configured;

        expect($instance->getIncrementing())->toBeTrue("{$model} should auto-increment under bigint")
            ->and($instance->getKeyType())->toBe('int', "{$model} key type should be int under bigint");
    }
});

it('assigns an auto-increment integer key on create under bigint', function (): void {
    // actor_id columns follow the space's own id strategy too (bigint here), so
    // the fixture must itself be a plain integer — a uuid string does not fit.
    $channel = Channel::query()->create([
        'type' => 'group',
        'created_by_type' => 'user', 'created_by_id' => '1',
    ]);

    expect($channel->getKey())->toBeInt()
        ->and($channel->getKey())->toBeGreaterThan(0);

    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '1',
        'type' => MessageType::Regular,
        'status' => 'sent',
    ]);

    expect($message->getKey())->toBeInt()->toBeGreaterThan(0);

    // A second channel increments the key — proves real auto-increment, not a
    // one-off cast.
    $second = Channel::query()->create([
        'type' => 'group',
        'created_by_type' => 'user', 'created_by_id' => '1',
    ]);

    expect($second->getKey())->toBe($channel->getKey() + 1);
});

it('resolves a bigint key only by its canonical spelling on every driver', function (): void {
    $channel = Channel::query()->create(['type' => 'group', 'created_by_type' => 'user', 'created_by_id' => '1']);
    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '1',
        'type' => MessageType::Regular,
        'status' => 'sent',
    ]);
    $channels = app(ChannelRepository::class);
    $messages = app(MessageRepository::class);
    $channelKey = (string) $channel->getKey();
    $messageKey = (string) $message->getKey();

    expect($channels->find($channelKey)?->getKey())->toBe($channel->getKey())
        ->and($messages->find($messageKey)?->getKey())->toBe($message->getKey());

    // SQLite integer affinity and MySQL implicit casts would match these to the same row.
    foreach (['0'.$channelKey, $channelKey.'abc', ' '.$channelKey, '+'.$channelKey] as $alias) {
        expect($channels->find($alias))->toBeNull("channel alias [{$alias}]")
            ->and($channels->findIncludingTrashed($alias))->toBeNull("trashed channel alias [{$alias}]");
    }

    foreach (['0'.$messageKey, $messageKey.'abc', $messageKey.'.0'] as $alias) {
        expect($messages->find($alias))->toBeNull("message alias [{$alias}]")
            ->and($messages->findWithTrashed($alias))->toBeNull("trashed message alias [{$alias}]");
    }
});
