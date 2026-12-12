<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Documents\Data\NodeStateKey;
use Chatom\Documents\Data\NodeStateReadBatch;
use Chatom\Documents\Data\NodeStateReference;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Poll\Enums\PollProjection;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Internal\Persistence\PollStateStore;
use Chatom\Poll\Internal\Repair\PollTallyRebuilder;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Repair\Data\RepairScope;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Tests\Support\Schema\SchemaDdl;
use Illuminate\Support\Facades\DB;

it('retains poll space and key strategy through hydration and related ballot writes', function (): void {
    config()->set('database.connections.poll_storage', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
    $spaces = [
        new SchemaSpace('a', false, 'poll_storage', '', IdStrategy::Bigint, 'a'),
        new SchemaSpace('b', false, 'poll_storage', '', IdStrategy::Bigint, 'b'),
    ];
    $compiled = SchemaDdl::compile($spaces);
    $runner = new SchemaStepRunner($compiled, app('db'));
    foreach ($compiled->plan() as $step) {
        $runner->up($step->space, $step->component, $step->step);
    }
    foreach ($spaces as $space) {
        $connection = DB::connection($space->connection);
        $connection->table($space->table('channels'))->insert(['id' => 1, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => '1']);
        $connection->table($space->table('messages'))->insert(['id' => 1, 'channel_id' => 1, 'position' => 1, 'position_source' => 'commit', 'sender_type' => 'user', 'sender_id' => '1', 'type' => 'text', 'status' => 'sent']);
        $poll = PollExtension::forSpace($space)->newQuery()->create(['message_id' => 1, 'instance_id' => 'poll-1', 'version' => 1, 'data' => []]);
        $poll = $poll->fresh();
        expect($poll->chatomSpaceId())->toBe($space->id)
            ->and($poll->getKeyType())->toBe('int')->and($poll->getIncrementing())->toBeTrue()
            ->and($poll->message->getTable())->toBe($space->table('messages'));
        $poll->votes()->create(['actor_type' => 'user', 'actor_id' => '1', 'option_id' => 'A']);
        $poll->votes()->create(['actor_type' => 'bot', 'actor_id' => '1', 'option_id' => 'B']);
        expect($poll->votes()->count())->toBe(2)
            ->and($poll->votes()->first()->poll->chatomSpaceId())->toBe($space->id)
            ->and(PollVote::forSpace($space)->newQuery()->where('actor_type', 'bot')->value('option_id'))->toBe('B');
    }
    $resolver = Mockery::mock(SchemaSpaceResolver::class);
    $resolver->shouldReceive('resolve')->with('a')->times(4)->andReturn($spaces[0]);
    app()->instance(SchemaSpaceResolver::class, $resolver);
    $transactions = Mockery::mock(SpaceTransactions::class);
    $transactions->shouldReceive('connection')->andReturn(DB::connection('poll_storage'));
    app()->instance(SpaceTransactions::class, $transactions);
    $store = app(PollStateStore::class);
    $spaceId = SpaceId::from('a');
    $alias = new NodeStateReference(MessageId::from('01'), 'chatom.poll', 'poll-1');
    $canonical = new NodeStateReference(MessageId::from('1'), 'chatom.poll', 'poll-1');
    $foreign = new NodeStateReference(MessageId::from('1'), 'acme.other', 'other-1');
    expect($store->exists(new NodeStateKey($spaceId, $alias->message, $alias->nodeSlug, $alias->instanceId)))->toBeFalse()
        ->and($store->readMany(new NodeStateReadBatch($spaceId, [$alias])))->toBe([]);
    $states = $store->readMany(new NodeStateReadBatch($spaceId, [$alias, $canonical]));
    expect($states)->toHaveCount(1)->and($states[0]->reference)->toBe($canonical)
        ->and(fn () => $store->readMany(new NodeStateReadBatch($spaceId, [$canonical, $foreign])))->toThrow(LogicException::class);

    $rebuilderResolver = Mockery::mock(SchemaSpaceResolver::class);
    $rebuilderResolver->shouldReceive('resolve')->with('a')->andReturn($spaces[0]);
    app()->instance(SchemaSpaceResolver::class, $rebuilderResolver);

    $messages = Mockery::mock(MessageSnapshotReader::class);
    $messages->shouldReceive('find')->andReturnNull();
    app()->instance(MessageSnapshotReader::class, $messages);
    $poll = PollExtension::forSpace($spaces[0])->newQuery()->sole();
    $poll->forceFill(['data' => ['tallies' => ['A' => true, 'B' => true], 'totalVotes' => 1.9]])->save();
    $space = (new Space)->id('a');
    $scope = new RepairScope('a', PollProjection::Tally, [(string) $poll->getKey()], ActorRef::of('operator', 'repair'));
    $rebuilder = new PollTallyRebuilder;
    expect($rebuilder->inspect($space, $scope)->drifted)->toBe(1);
    DB::connection('poll_storage')->transaction(fn () => $rebuilder->applyOne($space, (string) $poll->getKey()));
    expect($rebuilder->inspect($space, $scope)->drifted)->toBe(0)
        ->and($poll->fresh()->data)->toBe(['tallies' => ['A' => 1, 'B' => 1], 'totalVotes' => 2])
        ->and(PollExtension::forSpace($spaces[1])->newQuery()->sole()->data)->toBe([]);
    DB::connection('poll_storage')->table('a_messages')->delete();
    expect(DB::connection('poll_storage')->table('a_poll_votes')->count())->toBe(0)
        ->and(DB::connection('poll_storage')->table('b_poll_votes')->count())->toBe(2);
});
