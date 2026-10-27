<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\OpenDirectChannel;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Models\Message;
use Chatom\Notifications\Internal\PushIdentity;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Repair\Internal\Services\MemberCountRebuilder;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Fixtures\Api\PushFixture as F;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaChannel;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMember;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMessage;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('orders competing send and membership transactions on the common server channel lock', function (bool $sendFirst): void {
    if (F::db()->getDriverName() === 'sqlite') {
        // SQLite has no row locks. Its serial-writer lock failure must be rolled back before retry.
        $dsn = 'sqlite:file:push-cutoff-'.getmypid().'-'.($sendFirst ? 'send' : 'join').'?mode=memory&cache=shared';
        $a = new PDO($dsn);
        $b = new PDO($dsn);
        expect($a->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC)[0]['file'])->toBe('');
        $a->exec('CREATE TABLE counter (position INTEGER NOT NULL)');
        $a->exec('INSERT INTO counter VALUES (0)');
        $a->beginTransaction();
        $a->exec('UPDATE counter SET position=position+1');
        $b->beginTransaction();
        expect(fn () => $b->exec('UPDATE counter SET position=position+1'))->toThrow(PDOException::class, 'locked');
        $b->rollBack();
        $a->commit();
        $b->beginTransaction();
        $position = (int) $b->query('SELECT position FROM counter')->fetchColumn();
        $b->commit();
        expect($position)->toBe(1);

        return;
    }
    $channel = F::channel(0);
    $join = static fn () => app(SpaceTransactions::class)->run(F::space(), static function () use ($channel): void {
        $repo = app(ChannelRepository::class);
        $repo->transitionMembershipAdd($repo->lockMembershipTransition((string) $channel->getKey(), ActorRef::of('user', 'racing')), MemberRole::Member);
    });
    $send = static fn () => F::send($channel);
    F::race($sendFirst ? $send : $join, $sendFirst ? $join : $send);
    expect(F::db()->table('chatom_members')->where('actor_id', 'racing')->value('notification_join_position'))->toBe($sendFirst ? 1 : 0);
    F::drain();
    expect(F::$sent)->toHaveCount($sendFirst ? 0 : 1);
})->with([true, false]);

it('serializes every actual new seat and rejoin against message position even at equal timestamps', function (): void {
    $this->travelTo(now()->startOfSecond());
    $channel = F::channel(0);
    $actor = ActorRef::of('user', 'later');
    $repo = app(ChannelRepository::class);
    $transition = static function (bool $add) use ($channel, $actor, $repo) {
        return app(SpaceTransactions::class)->run(F::space(), function () use ($channel, $actor, $repo, $add) {
            $locked = $repo->lockMembershipTransition((string) $channel->getKey(), $actor);

            return $add ? $repo->transitionMembershipAdd($locked, MemberRole::Member) : $repo->transitionMembershipRemove($locked);
        });
    };
    $first = F::send($channel);
    $transition(true);
    expect(F::db()->table('chatom_members')->where('actor_id', 'later')->value('notification_join_position'))->toBe(1);
    F::drain();
    expect(F::$sent)->toBe([]);
    $second = F::send($channel);
    $transition(true); // active no-op preserves watermark
    F::drain();
    expect(F::$sent)->toHaveCount(1)->and(F::$sent[0][1]->data['message_id'])->toBe($second->message->id->value);
    $transition(false);
    $transition(true); // before third send, eligible for third
    $third = F::send($channel);
    F::drain(1); // child captured old incarnation
    $transition(false);
    $transition(true); // after third send: cancel old child
    F::drain();
    expect(F::$sent)->toHaveCount(1)->and(F::db()->table('chatom_members')->where('actor_id', 'later')->value('notification_join_position'))->toBe(3)
        ->and($first->message->createdAt)->toEqual($third->message->createdAt);
    $this->travelBack();
});

it('uses byte-length framed parent and recipient identities without delimiter or actor collisions', function (): void {
    expect(PushIdentity::frame(['é', '42']))->toBe(pack('N', 2).pack('N', 2).'é'.pack('N', 2).'42')
        ->and(PushIdentity::parent('a|b', 'c'))->not->toBe(PushIdentity::parent('a', 'b|c'))
        ->and(PushIdentity::recipient('probe', ActorRef::of('user', '42'), 0))->not->toBe(PushIdentity::recipient('probe', ActorRef::of('use', 'r42'), 0))
        ->and(PushIdentity::recipient('probe', ActorRef::of('user', '042'), 0))->not->toBe(PushIdentity::recipient('probe', ActorRef::of('user', '42'), 0))
        ->and(PushIdentity::parent('é', 'probe'))->toMatch('/^[0-9a-f]{64}$/D')
        ->and(fn () => PushIdentity::parent('', 'probe'))->toThrow(InvalidArgumentException::class, 'PUSH_IDENTITY_EMPTY_FIELD')
        ->and(fn () => PushIdentity::recipient('probe', ActorRef::of('user', '42'), -1))->toThrow(InvalidArgumentException::class);
});

it('does not decrease the cutoff counter when messages are deleted or projection repair recounts', function (): void {
    $channel = F::channel(0);
    F::send($channel);
    Message::query()->delete();
    F::db()->table('chatom_channels')->where('id', $channel->getKey())->update(['member_count' => 999]);
    app(SpaceTransactions::class)->run(F::space(), fn () => app(MemberCountRebuilder::class)->applyOne(app(SpaceDefinitions::class)->default(), (string) $channel->getKey()));
    $repo = app(ChannelRepository::class);
    app(SpaceTransactions::class)->run(F::space(), function () use ($repo, $channel): void {
        $repo->transitionMembershipAdd($repo->lockMembershipTransition((string) $channel->getKey(), ActorRef::of('user', 'new')), MemberRole::Member);
    });
    expect(F::db()->table('chatom_channels')->value('next_message_position'))->toBe(1)
        ->and(F::db()->table('chatom_members')->where('actor_id', 'new')->value('notification_join_position'))->toBe(1);
    expect(F::send($channel)->message->position)->toBe(2);
});

it('uses native bigint UUID and ULID pagination and excludes later joins below and above the cursor', function (string $strategy): void {
    $original = app(SpaceRegistry::class);
    IsolatedSpaceDatabase::register('push_alpha');
    $builder = (new Space)->id('alpha')->idStrategy($strategy)->tablePrefix('alpha_chat')->connection('push_alpha')
        ->channelType('messaging')->features(['attachments' => false])->models([
            'channel' => AlphaChannel::class,
            'member' => AlphaMember::class,
            'message' => AlphaMessage::class,
        ]);
    $space = spaceRegistryFixture($original, $builder)->get('alpha');

    try {
        (new SchemaFixtures)->migrate($space);
        $id = $space->spaceId();
        $db = app(SpaceTransactions::class)->connection($id);
        $key = static fn (int $n): string => match ($strategy) {
            'bigint' => (string) $n, 'ulid' => str_pad((string) $n, 26, '0', STR_PAD_LEFT),
            default => '00000000-0000-7000-8000-'.str_pad((string) $n, 12, '0', STR_PAD_LEFT),
        };
        $repo = app(ChannelRepository::class);
        $channel = app(SpaceTransactions::class)->run($id, static function () use ($repo): Channel {
            $channel = $repo->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => '1'], 'alpha');
            $repo->seatNewRoster($channel, ActorRef::of('user', '1'), [], 'alpha');

            return $channel;
        });
        $rows = [];
        for ($i = 1; $i <= 201; $i++) {
            $rows[] = ['id' => $key($i * 10), 'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => 'cutoff-'.$i,
                'channel_role' => 'member', 'revision' => 1, 'joined_at' => now(), 'notifications' => true, 'notification_join_position' => 0];
        }
        $db->table('alpha_chat_members')->insert($rows);
        $sent = app(Messages::class)->send(SendMessage::text(ChannelId::from((string) $channel->getKey()), ActorRef::of('user', '1'), 'keys', $id));
        $relay = app(DeliveryRelay::class);
        $relay->processSpace($id, 1);
        foreach ([5, 9990] as $later) {
            $db->table('alpha_chat_members')->insert([...$rows[0], 'id' => $key($later), 'actor_id' => 'later-'.$later, 'notification_join_position' => $sent->message->position]);
        }
        $relay->processSpace($id, 1000);
        expect(F::$sent)->toHaveCount(201)->and(array_filter(F::$sent, static fn ($call): bool => str_starts_with($call[0]->id, 'later-')))->toBe([])
            ->and($db->table('alpha_chat_outbox_deliveries')->where('consumer_key', 'core.push.fanout')->value('status'))->toBe('succeeded');
    } finally {
        app()->instance(SpaceRegistry::class, $original);
        IsolatedSpaceDatabase::tearDown();
    }
})->with(['bigint', 'uuid7', 'ulid']);

it('preserves watermark through no-op role mute and preference transitions', function (): void {
    $channel = F::channel();
    F::send($channel);
    $repo = app(ChannelRepository::class);
    $actor = ActorRef::of('user', 'recipient-0');
    app(SpaceTransactions::class)->run(F::space(), function () use ($repo, $channel, $actor): void {
        $locked = $repo->lockMembershipTransition((string) $channel->getKey(), $actor);
        $repo->transitionMembershipAdd($locked, MemberRole::Member);
        $repo->transitionMembershipRole($locked, MemberRole::Owner, 1);
        $repo->transitionMembershipMute($locked, now()->addDay());
    });
    F::db()->table('chatom_members')->where('actor_id', 'recipient-0')->update(['notifications' => false]);
    F::db()->table('chatom_members')->where('actor_id', 'recipient-0')->update(['notifications' => true]);
    expect(F::db()->table('chatom_members')->where('actor_id', 'recipient-0')->value('notification_join_position'))->toBe(0);
    F::drain();
    expect(F::$sent)->toHaveCount(1);
});

it('backfills existing active and inactive seats to zero and rewrites inactive seats on rejoin', function (): void {
    $channel = F::channel();
    F::send($channel);
    $runner = app(SchemaStepRunner::class);
    $step = '2026_10_24_000020_add_notification_join_position';
    $runner->down('default', 'core', $step);
    F::db()->table('chatom_members')->where('actor_id', 'recipient-0')->update(['left_at' => now()]);
    $runner->up('default', 'core', $step);
    expect(F::db()->table('chatom_members')->pluck('notification_join_position')->unique()->all())->toBe([0]);
    app(SpaceTransactions::class)->run(F::space(), function () use ($channel): void {
        $repo = app(ChannelRepository::class);
        $repo->transitionMembershipAdd($repo->lockMembershipTransition((string) $channel->getKey(), ActorRef::of('user', 'recipient-0')), MemberRole::Member);
    });
    expect(F::db()->table('chatom_members')->where('actor_id', 'recipient-0')->value('notification_join_position'))->toBe(1);
    F::drain();
    expect(F::$sent)->toBe([]);
});

it('initializes direct group and Forum-type bootstrap seats through the common repository watermark', function (string $type): void {
    $channels = app(Channels::class);
    $first = ActorRef::of('user', '1');
    $second = ActorRef::of('user', '2');
    $view = $type === 'direct'
        ? $channels->openDirect(new OpenDirectChannel($first, $second))
        : $channels->create(new CreateChannel($type, $first, members: [$second]));
    expect(F::db()->table('chatom_members')->where('channel_id', $view->id->value)->pluck('notification_join_position')->all())->toBe([0, 0]);
})->with(['direct', 'messaging', 'forum_topic']);
