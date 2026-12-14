<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Notifications\Internal\PushFanout;
use Chatom\Notifications\Internal\PushIdentity;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\Enums\DeliveryOutcome;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryOperator;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Fixtures\Api\PushFixture as F;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaChannel;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMember;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMessage;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('stages every row of exact hundred-row cohorts before succeeding', function (int $count): void {
    F::send(F::channel($count - 1)); // The sender is also a raw cohort row.
    $leases = app(DeliveryLeases::class);
    for ($page = 0; $page < intdiv($count, 100); $page++) {
        $claim = $leases->claim(F::space())[0];
        $result = app()->make(PushFanout::class, ['claim' => $claim])->deliver($claim->record);
        $final = $page === intdiv($count, 100) - 1;
        expect($result->outcome)->toBe($final ? DeliveryOutcome::Succeeded : DeliveryOutcome::Continued)
            ->and($leases->settle($claim, $result))->toBeTrue()
            ->and(F::rows()->value('status'))->toBe($final ? 'succeeded' : 'pending')
            ->and(F::rows()->value('last_error_code'))->toBeNull()
            ->and(F::rows('core.push')->count())->toBe(($page + 1) * 100 - 1);
        F::rows('core.push')->update(['available_at' => '2099-01-01 00:00:00']);
    }
    F::retry();
    F::drain();
    expect(F::$sent)->toHaveCount($count - 1)->and(F::$bulk)->toBe([]);
})->with([100, 200, 300]);

it('settles changed numeric cursors and rejects the same cursor on every database', function (): void {
    $original = app(SpaceRegistry::class);
    IsolatedSpaceDatabase::register('push_alpha');
    $builder = (new Space)->id('alpha')->idStrategy('bigint')->tablePrefix('alpha_chat')->connection('push_alpha')
        ->channelType('messaging')->features(['attachments' => false])->models([
            'channel' => AlphaChannel::class, 'member' => AlphaMember::class, 'message' => AlphaMessage::class,
        ]);
    $space = spaceRegistryFixture($original, $builder)->get('alpha');

    try {
        (new SchemaFixtures)->migrate($space);
        $id = $space->spaceId();
        $db = app(SpaceTransactions::class)->connection($id);
        $repo = app(ChannelRepository::class);
        $channel = app(SpaceTransactions::class)->run($id, function () use ($repo) {
            $channel = $repo->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => '1'], 'alpha');
            $repo->seatNewRoster($channel, ActorRef::of('user', '1'), [], 'alpha');

            return $channel;
        });
        $members = [];
        for ($i = 0; $i < 1300; $i++) {
            $members[] = ['channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => 'recipient-'.$i,
                'channel_role' => 'member', 'revision' => 1, 'joined_at' => now(), 'notifications' => false, 'notification_join_position' => 0];
        }
        foreach (array_chunk($members, 100) as $page) {
            $db->table('alpha_chat_members')->insert($page);
        }
        app(Messages::class)->send(SendMessage::text(ChannelId::from((string) $channel->getKey()), ActorRef::of('user', '1'), 'numeric cursor', $id));
        $leases = app(DeliveryLeases::class);
        $rows = fn () => $leases->rows($id)->where('consumer_key', 'core.push.fanout');
        for ($page = 1; $page <= 2; $page++) {
            $claim = $leases->claim($id)[0];
            $previous = $claim->record->progress;
            $result = app()->make(PushFanout::class, ['claim' => $claim])->deliver($claim->record);
            expect(json_decode($rows()->value('progress'), true))->toBe(['last_member_id' => (string) ($page * 100)])
                ->and($claim->record->progress)->toBe($previous)->and($rows()->value('attempts'))->toBe(0)
                ->and($result->outcome)->toBe(DeliveryOutcome::Continued)
                ->and($leases->settle($claim, $result))->toBeTrue()
                ->and($rows()->value('status'))->toBe('pending')->and($rows()->value('last_error_code'))->toBeNull();
        }
        $claim = $leases->claim($id)[0];
        // Even a reset failure budget alone is not evidence of a changed checkpoint.
        $rows()->update(['attempts' => 0]);
        expect($leases->settle($claim, DeliveryResult::continued(new DateTimeImmutable('@0'))))->toBeTrue()
            ->and(json_decode($rows()->value('progress'), true))->toBe($claim->record->progress)
            ->and($rows()->value('last_error_code'))->toBe('DELIVERY_CONTINUATION_WITHOUT_PROGRESS');
        $rows()->update(['available_at' => DeliveryClock::now($db)]);
        app(DeliveryRelay::class)->processSpace($id, 12);
        expect($rows()->value('status'))->toBe('succeeded')->and($rows()->value('attempts'))->toBe(0)
            ->and($rows()->value('last_error_code'))->toBeNull()->and(F::$sent)->toBe([]);
    } finally {
        app()->instance(SpaceRegistry::class, $original);
        IsolatedSpaceDatabase::tearDown();
    }
});

it('advances a zero-child first page and delivers eligible recipients on both later pages', function (bool $none): void {
    $channel = F::channel(201);
    $ids = F::db()->table('chatom_members')->orderBy('id')->pluck('id');
    F::db()->table('chatom_members')->whereIn('id', $none ? $ids->all() : $ids->take(100)->all())->update(['notifications' => false]);
    F::send($channel);
    F::drain(1);
    $first = F::rows()->sole();
    expect($first->status)->toBe('pending')->and($first->attempts)->toBe(0)->and(json_decode($first->progress, true)['last_member_id'])->toBe((string) $ids[99])
        ->and(F::rows('core.push')->count())->toBe(0);
    F::drain(1);
    expect(F::rows()->value('status'))->toBe('pending')->and(F::rows('core.push')->count())->toBe($none ? 0 : 100);
    // Force parent next: claims otherwise fairly interleave children with subsequent parent pages.
    F::rows('core.push')->update(['available_at' => '2099-01-01 00:00:00']);
    F::drain(1);
    expect(F::rows()->value('status'))->toBe('succeeded')->and(F::rows('core.push')->count())->toBe($none ? 0 : 102);
    F::retry();
    F::drain();
    expect(F::$sent)->toHaveCount($none ? 0 : 102);
})->with([false, true]);

it('checkpoints more than twelve successful pages without exhausting the failure budget', function (): void {
    F::send(F::channel(1301));
    F::db()->table('chatom_members')->update(['notifications' => false]);
    F::drain(14);
    expect(F::rows()->value('status'))->toBe('succeeded')->and(F::rows()->value('attempts'))->toBe(0)
        ->and(F::rows('core.push')->count())->toBe(0)->and(F::$sent)->toBe([]);
});

it('atomically rolls back children and checkpoint before commit and resumes after a lost settlement', function (): void {
    F::send(F::channel(201));
    $claim = app(DeliveryLeases::class)->claim(F::space())[0];
    $fail = true;
    DB::listen(static function (QueryExecuted $q) use (&$fail): void {
        if ($fail && str_contains($q->sql, 'outbox_deliveries') && str_starts_with(strtolower($q->sql), 'update') && str_contains($q->sql, 'progress')) {
            $fail = false;

            throw new RuntimeException('checkpoint commit fault');
        }
    });
    $handler = app()->make(PushFanout::class, ['claim' => $claim]);
    expect(fn () => $handler->deliver($claim->record))->toThrow(RuntimeException::class, 'checkpoint commit fault');
    expect(F::rows()->value('progress'))->toBeNull()->and(F::rows('core.push')->count())->toBe(0);
    $handler->deliver($claim->record); // page committed, crash before release
    $cursor = F::rows()->value('progress');
    expect(F::rows('core.push')->count())->toBe(99)->and(F::rows()->value('attempts'))->toBe(0);
    F::expire();
    F::retry();
    F::drain();
    expect(F::rows()->value('progress'))->not->toBe($cursor)->and(F::rows()->value('status'))->toBe('succeeded')
        ->and(F::rows('core.push')->count())->toBe(201)->and(F::$sent)->toHaveCount(201);
});

it('rejects stale leases and continuation without an advancing durable checkpoint', function (): void {
    F::send();
    $leases = app(DeliveryLeases::class);
    $claim = $leases->claim(F::space())[0];
    expect($leases->settle($claim, DeliveryResult::continued(new DateTimeImmutable('@0'))))->toBeTrue()
        ->and(F::rows()->value('last_error_code'))->toBe('DELIVERY_CONTINUATION_WITHOUT_PROGRESS');
    F::retry();
    $stale = $leases->claim(F::space())[0];
    F::expire();
    F::retry();
    $current = $leases->claim(F::space())[0];
    expect(fn () => app()->make(PushFanout::class, ['claim' => $stale])->deliver($stale->record))->toThrow(LogicException::class, 'PUSH_FANOUT_LEASE_LOST')
        ->and($leases->settle($stale, DeliveryResult::succeeded()))->toBeFalse()->and(F::rows('core.push')->count())->toBe(0);
    app(DeliveryRelay::class)->dispatch($current);
    expect(F::rows()->value('status'))->toBe('succeeded');
});

it('keeps a poison page bounded and redrives from the last committed cursor with the same parent identity', function (): void {
    F::send(F::channel(201));
    F::drain(1);
    F::rows('core.push')->update(['available_at' => '2099-01-01 00:00:00']);
    $parent = F::rows()->sole();
    $payload = json_decode($parent->payload, true);
    $cursor = json_decode($parent->progress, true)['last_member_id'];
    $member = F::db()->table('chatom_members')->where('id', '>', $cursor)->orderBy('id')->first();
    $actor = ActorRef::of($member->actor_type, $member->actor_id);
    $destination = PushIdentity::recipient('probe', $actor, 0);
    app(SpaceTransactions::class)->run(F::space(), fn () => app(DeliveryWriter::class)->stage(F::space(),
        DeliverySource::event($parent->source_id), 'core.push', $destination,
        [...$payload, 'member_id' => (string) $member->id, 'recipient' => ['type' => $actor->type, 'id' => $actor->id], 'notification_join_position' => '0', 'changed_bytes' => true]));
    F::rows('core.push')->where('destination_key', $destination)->update(['available_at' => '2099-01-01 00:00:00']);
    for ($i = 0; $i < 12; $i++) {
        F::retry();
        F::rows('core.push')->update(['available_at' => '2099-01-01 00:00:00']);
        F::drain(1);
    }
    expect(F::rows()->value('status'))->toBe('dead')->and(F::rows()->value('progress'))->toBe($parent->progress)
        ->and(F::rows()->value('attempts'))->toBe(12)->and(F::rows('core.push')->count())->toBe(100);
    F::rows('core.push')->where('destination_key', $destination)->delete();
    expect(app(DeliveryOperator::class)->redrive(F::space(), DeliveryId::from($parent->delivery_id), 1,
        ActorRef::of('user', 'operator'), 'fixture-repair'))->toBeTrue();
    F::retry();
    F::drain();
    expect(F::rows()->value('delivery_id'))->toBe($parent->delivery_id)->and(F::rows()->value('status'))->toBe('succeeded')->and(F::$sent)->toHaveCount(201);
});

it('honors cancellation before a page and between its checkpoint and settlement without releasing another page', function (bool $afterCheckpoint): void {
    F::send(F::channel(201));
    $leases = app(DeliveryLeases::class);
    $claim = $leases->claim(F::space())[0];
    $result = $afterCheckpoint ? app()->make(PushFanout::class, ['claim' => $claim])->deliver($claim->record) : null;
    $progress = F::rows()->value('progress');
    expect(app(DeliveryOperator::class)->cancel(F::space(), $claim->record->deliveryId, 'leased', 1,
        ActorRef::of('user', 'operator'), 'cancel-fanout'))->toBeTrue();

    if ($result === null) {
        app(DeliveryRelay::class)->dispatch($claim);
    } else {
        expect($leases->settle($claim, $result))->toBeTrue();
    }
    expect(F::rows()->value('status'))->toBe('cancelled')->and(F::rows()->value('progress'))->toBe($progress)
        ->and(F::rows('core.push')->count())->toBe($afterCheckpoint ? 99 : 0);
    expect(fn () => app()->make(PushFanout::class, ['claim' => $claim])->deliver($claim->record))->toThrow(LogicException::class, 'PUSH_FANOUT_LEASE_LOST');
    expect(F::rows('core.push')->count())->toBe($afterCheckpoint ? 99 : 0);
})->with([false, true]);
