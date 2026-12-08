<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\MessagePurge;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\PurgeMessage;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

it('exposes ChannelNamer SPI for default naming and host rebinding', function (): void {
    /** @var ChannelNamer $defaultNamer */
    $defaultNamer = app(ChannelNamer::class);
    $space = SpaceId::from('default');
    $actor = ActorRef::of('user', 'actor-1');

    expect($defaultNamer->channel($space, 'chan-1'))->toBe('chatom.channel.chan-1')
        ->and($defaultNamer->presence($space, 'chan-1'))->toBe('chatom.channel.chan-1')
        ->and($defaultNamer->user($actor))->toBe('chatom.user.user:actor-1');

    app()->bind(ChannelNamer::class, static fn (): ChannelNamer => new class implements ChannelNamer
    {
        public function channel(SpaceId $space, string $channelId): string
        {
            return 'host.tenant.'.$space->value.'.'.$channelId;
        }

        public function presence(SpaceId $space, string $channelId): string
        {
            return 'host.presence.'.$space->value.'.'.$channelId;
        }

        public function user(ActorRef $actor): string
        {
            return 'host.user.'.$actor->type.'.'.$actor->id;
        }
    });

    /** @var ChannelNamer $rebound */
    $rebound = app(ChannelNamer::class);
    expect($rebound->channel($space, 'chan-1'))->toBe('host.tenant.default.chan-1')
        ->and($rebound->presence($space, 'chan-1'))->toBe('host.presence.default.chan-1')
        ->and($rebound->user($actor))->toBe('host.user.user.actor-1');
});

it('purges active and soft-deleted messages via MessagePurge and Messages::purge with receipt tombstone', function (): void {
    $sender = ActorRef::of('user', (string) Str::uuid7());
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => $sender->type,
        'created_by_id' => $sender->id,
    ]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => $sender->type,
        'actor_id' => $sender->id,
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    /** @var Messages $messages */
    $messages = app(Messages::class);
    /** @var MessagePurge $purger */
    $purger = app(MessagePurge::class);

    $first = $messages->send(new SendMessage(
        channel: ChannelId::from((string) $channel->getKey()),
        sender: $sender,
        content: MessageDocument::fromPlainText('gdpr-erasure-target-1'),
        clientMessageId: 'purge-spi-1',
    ));

    $second = $messages->send(new SendMessage(
        channel: ChannelId::from((string) $channel->getKey()),
        sender: $sender,
        content: MessageDocument::fromPlainText('gdpr-erasure-target-2'),
        clientMessageId: 'purge-spi-2',
    ));

    // Purge first via Messages::purge()
    $messages->purge(new PurgeMessage(message: $first->message->id));

    // Soft-delete second first, then purge via MessagePurge SPI
    $messages->delete(new DeleteMessage(
        message: $second->message->id,
        actor: $sender,
        scope: DeleteScope::Everyone,
        expectedRevision: $second->message->revision,
    ));
    $purger->purge(new PurgeMessage(message: $second->message->id));

    expect(Message::query()->withTrashed()->count())->toBe(0)
        ->and(IdempotencyReceipt::query()->where('client_key', 'purge-spi-1')->value('retention'))->toBe('resource_purged')
        ->and(IdempotencyReceipt::query()->where('client_key', 'purge-spi-2')->value('retention'))->toBe('resource_purged')
        ->and(fn () => $purger->purge(new PurgeMessage(message: $first->message->id)))->toThrow(MessageNotFoundException::class);
});
