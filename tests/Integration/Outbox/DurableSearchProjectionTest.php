<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\UpdateChannel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\Enums\ForumProjection;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Repair\ForumSearchRebuilder;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Data\RestorePostCommand;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Tests\Support\PortInputs;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Outbox\Internal\DeliveryClaim;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Plugins\Plugins;
use Chatom\Repair\Data\RepairScope;
use Chatom\Search\Data\SearchProjectionMutation;
use Chatom\Search\Enums\ProjectionMutationKind;
use Chatom\Search\Enums\ProjectionWriteResult;
use Chatom\Search\Internal\SearchProjectionDelivery;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Search\AtomicSearchSink;
use Chatom\Tests\Fixtures\Search\SearchSinkPlugin;
use Chatom\Tests\Support\Composition\ForumPortFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

pest()->group('committed-baseline');

beforeEach(function (): void {
    ForumPortFixture::configure();
    app()->instance('chatom.plugins', [...Plugins::registered(app()), SearchSinkPlugin::class]);
    ChatomConfig::override(['chatom.search_projection.destination' => null, 'chatom.drivers.search' => 'null']);
    $this->sink = null;
    $this->sinkLevels = [];
    $test = $this;
    app()->bind(AtomicSearchSink::class, static function () use ($test): AtomicSearchSink {
        $test->sinkLevels[] = app(SpaceTransactions::class)->connection(SpaceId::from('forum'))->transactionLevel();

        return $test->sink ??= new AtomicSearchSink;
    });
});

function searchProjectionRows(): Builder
{
    return app(DeliveryLeases::class)->rows(SpaceId::from('forum'))->where('consumer_key', 'core.search');
}

function searchProjectionPayload(string $message, string $kind = 'upsert'): array
{
    $rows = searchProjectionRows()->orderByDesc('id')->get();
    foreach ($rows as $row) {
        $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);

        if ($payload['message_id'] === $message && $payload['kind'] === $kind) {
            return $payload;
        }
    }

    throw new LogicException('Missing search projection fixture.');
}

it('converges search inspection and repair when the source channel message or topic disappears', function (string $missing, bool $external): void {
    if ($external) {
        ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    }
    $topic = ForumPortFixture::topic();
    $id = (string) $topic->first_message_id;
    $space = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));
    $db = app(SpaceTransactions::class)->connection($space->spaceId());
    $repair = app(ForumSearchRebuilder::class);
    $scope = new RepairScope('forum', ForumProjection::Search, [$id], ActorRef::of('operator', 'source-repair'));
    match ($missing) {
        'channel' => ForumChannel::query()->whereKey($topic->channel_id)->delete(),
        'message' => ForumMessage::query()->whereKey($id)->delete(),
        'topic' => ForumTopic::query()->whereKey($topic->channel_id)->delete(),
    };
    $sources = static fn (): array => [
        $db->table((new ForumChannel)->getTable())->get()->all(),
        $db->table((new ForumMessage)->getTable())->get()->all(),
        $db->table((new ForumTopic)->getTable())->get()->all(),
    ];
    $before = $sources();
    $pending = searchProjectionRows()->count();
    expect($repair->inspect($space, $scope)->drifted)->toBe(1)
        ->and(ForumSearchDocument::query()->whereKey($id)->exists())->toBeTrue()
        ->and(searchProjectionRows()->count())->toBe($pending);
    $repair->applyOne($space, $id);
    $rows = searchProjectionRows()->get()->toArray();
    expect($repair->inspect($space, $scope)->drifted)->toBe(0)
        ->and(ForumSearchDocument::query()->whereKey($id)->exists())->toBeFalse();
    $repair->applyOne($space, $id);
    expect($repair->inspect($space, $scope)->drifted)->toBe(0)
        ->and(searchProjectionRows()->get()->toArray())->toEqual($rows)
        ->and($sources())->toEqual($before);

    if ($external) {
        expect(searchProjectionPayload($id, 'delete')['document'])->toBe([]);
    }
})->with(['channel', 'message', 'topic'])->with([false, true]);

it('writes database search and dirty marks before the outer commit without a core search driver', function (): void {
    $space = SpaceId::from('forum');
    $connection = app(SpaceTransactions::class)->connection($space);
    $connection->beginTransaction();
    $topic = ForumPortFixture::topic();
    $id = MessageId::from((string) $topic->first_message_id);
    $created = ['body' => ForumSearchDocument::query()->whereKey($id->value)->value('body_text'),
        'needs_rerank' => $topic->fresh()->needs_rerank, 'delivery_rows' => searchProjectionRows()->count()];
    expect(ForumSearchDocument::query()->whereKey($id->value)->value('body_text'))->toBe('first')
        ->and($topic->fresh()->needs_rerank)->toBeTrue()->and(searchProjectionRows()->count())->toBe(0);
    app(Messages::class)->edit(new EditMessage($id, ActorRef::of('user', ForumPortFixture::OWNER),
        MessageDocument::fromPlainText('edited before commit'), 1, space: $space));
    $edited = ForumSearchDocument::query()->whereKey($id->value)->value('body_text');
    expect(ForumSearchDocument::query()->whereKey($id->value)->value('body_text'))->toBe('edited before commit');
    app(Messages::class)->delete(new DeleteMessage($id, ActorRef::of('user', ForumPortFixture::OWNER), DeleteScope::Everyone, 2, space: $space));
    $deleted = ['document_exists' => ForumSearchDocument::query()->whereKey($id->value)->exists(),
        'needs_rerank' => $topic->fresh()->needs_rerank, 'sink_levels' => $this->sinkLevels];
    expect(ForumSearchDocument::query()->whereKey($id->value)->exists())->toBeFalse()
        ->and($topic->fresh()->needs_rerank)->toBeFalse()->and($this->sinkLevels)->toBe([]);
    $connection->rollBack();
    $rolledBack = ['topics' => ForumTopic::query()->count(), 'messages' => ForumMessage::query()->count(), 'documents' => ForumSearchDocument::query()->count()];
    expect(ForumTopic::query()->count())->toBe(0)->and(ForumMessage::query()->count())->toBe(0)
        ->and(ForumSearchDocument::query()->count())->toBe(0);
    ConformanceProofControl::verify('tests/Integration/Outbox/DurableSearchProjectionTest.php::writes database search and dirty marks before the outer commit without a core search driver', 'outbox-search-projection/v1', ['created' => $created, 'edited_body' => $edited,
        'deleted' => $deleted, 'rolled_back' => $rolledBack,
        'outcome' => $rolledBack === ['topics' => 0, 'messages' => 0, 'documents' => 0] ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});

it('rolls back the domain write when synchronous database projection fails', function (): void {
    $fail = true;
    DB::listen(static function (QueryExecuted $query) use (&$fail): void {
        if ($fail && str_contains($query->sql, 'search_document') && str_starts_with(strtolower($query->sql), 'insert')) {
            $fail = false;

            throw new RuntimeException('search database write failed');
        }
    });
    expect(fn () => ForumPortFixture::topic())->toThrow(RuntimeException::class, 'search database write failed');
    expect(ForumTopic::query()->count())->toBe(0)->and(ForumMessage::query()->count())->toBe(0)
        ->and(ForumSearchDocument::query()->count())->toBe(0)->and(searchProjectionRows()->count())->toBe(0);
});

it('records external intent atomically and delivers only after commit with stable document identity', function (): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $space = SpaceId::from('forum');
    $connection = app(SpaceTransactions::class)->connection($space);
    $connection->beginTransaction();
    $topic = ForumPortFixture::topic();
    $payload = searchProjectionPayload((string) $topic->first_message_id);
    $staged = ['rows' => searchProjectionRows()->count(), 'status' => searchProjectionRows()->value('status'),
        'revision' => $payload['revision'], 'sink_levels' => $this->sinkLevels];
    expect(searchProjectionRows()->count())->toBe(1)->and(searchProjectionRows()->value('status'))->toBe('pending')
        ->and($payload['revision'])->toBe(1)->and($this->sinkLevels)->toBe([]);
    $connection->commit();
    app(DeliveryRelay::class)->processSpace($space, 10);
    $documentKeys = array_keys($payload['document']);
    sort($documentKeys);
    $delivered = ['sink_levels' => $this->sinkLevels, 'status' => searchProjectionRows()->value('status'),
        'sink_kind' => $this->sink->row($payload['document_id'])['kind'], 'document_keys' => $documentKeys];
    expect($this->sinkLevels)->toBe([0])->and(searchProjectionRows()->value('status'))->toBe('succeeded')
        ->and($this->sink->row($payload['document_id'])['kind'])->toBe('upsert')
        ->and(array_keys($payload['document']))->toEqualCanonicalizing(['channel_id', 'body', 'category_id', 'accepted', 'score']);
    app(ForumSearchRebuilder::class)->applyOne(app(SpaceDefinitions::class)->get($space), (string) $topic->first_message_id);
    $rowsAfterRepair = searchProjectionRows()->count();
    expect(searchProjectionRows()->count())->toBe(1);
    ConformanceProofControl::verify('tests/Integration/Outbox/DurableSearchProjectionTest.php::records external intent atomically and delivers only after commit with stable document identity', 'outbox-search-projection/v1', ['staged' => $staged, 'delivered' => $delivered,
        'rows_after_repair' => $rowsAfterRepair,
        'outcome' => $delivered['status'] === 'succeeded' ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});

it('rolls back external intents source sequence search and dirty markers together', function (): void {
    $observations = [];
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $connection = app(SpaceTransactions::class)->connection(SpaceId::from('forum'));
    expect(ConformanceProofControl::observeException(fn () => $connection->transaction(function (): void {
        ForumPortFixture::topic();
        expect(searchProjectionRows()->count())->toBe(1);

        throw new RuntimeException('rollback all');
    }), $observations, 'rollback'))->toThrow(RuntimeException::class, 'rollback all');
    expect(searchProjectionRows()->count())->toBe(0)->and(ForumTopic::query()->count())->toBe(0)
        ->and(ForumSearchDocument::query()->count())->toBe(0)
        ->and($connection->table('chatom_forum_search_projection_state')->count())->toBe(0)->and($this->sinkLevels)->toBe([]);
    ConformanceProofControl::verifyExceptions('tests/Integration/Outbox/DurableSearchProjectionTest.php::rolls back external intents source sequence search and dirty markers together', 'search-rollback/v1', $observations);
});

it('retries a lost external acknowledgement without changing the mutation or delivery key', function (): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $topic = ForumPortFixture::topic();
    $payload = searchProjectionPayload((string) $topic->first_message_id);
    $sink = app(AtomicSearchSink::class);
    $sink->loseResponse = true;
    $space = SpaceId::from('forum');
    app(DeliveryRelay::class)->processSpace($space, 1);
    expect(searchProjectionRows()->value('status'))->toBe('pending');
    searchProjectionRows()->update(['available_at' => DeliveryClock::now(app(SpaceTransactions::class)->connection($space))]);
    app(DeliveryRelay::class)->processSpace($space, 1);
    expect(searchProjectionRows()->value('status'))->toBe('succeeded')->and($sink->keys)->toHaveCount(2)
        ->and($sink->keys[0])->toBe($sink->keys[1])->and($sink->row($payload['document_id'])['revision'])->toBe(1);
});

it('cancels unsafe old upserts after visibility narrows without mutating their canonical payload', function (string $change): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $topic = ForumPortFixture::topic();
    $canonical = searchProjectionRows()->value('payload');
    match ($change) {
        'hidden' => ForumMessage::query()->whereKey($topic->first_message_id)->update(['status' => 'hidden']),
        'deleted' => ForumMessage::query()->whereKey($topic->first_message_id)->delete(),
        'policy' => ForumChannel::query()->whereKey($topic->channel_id)->update(['settings' => ['private' => true]]),
    };
    app(DeliveryRelay::class)->processSpace(SpaceId::from('forum'), 10);
    expect(searchProjectionRows()->value('status'))->toBe('cancelled')
        ->and(searchProjectionRows()->value('last_error_code'))->toBe('SEARCH_PROJECTION_VISIBILITY_NARROWED')
        ->and(searchProjectionRows()->value('payload'))->toBe($canonical)->and($this->sinkLevels)->toBe([]);
})->with(['hidden', 'deleted', 'policy']);

it('repairs already indexed public content after a channel becomes private even when the local body has no drift', function (): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $topic = ForumPortFixture::topic();
    $id = (string) $topic->first_message_id;
    $payload = searchProjectionPayload($id);
    $sink = app(AtomicSearchSink::class);
    $sink->loseResponse = true;
    $space = SpaceId::from('forum');
    app(DeliveryRelay::class)->processSpace($space, 1);
    expect(searchProjectionRows()->value('status'))->toBe('pending')
        ->and($sink->row($payload['document_id'])['document'])->toContain('first');

    ForumChannel::query()->whereKey($topic->channel_id)->update(['settings' => ['private' => true]]);
    searchProjectionRows()->update(['available_at' => DeliveryClock::now(app(SpaceTransactions::class)->connection($space))]);
    app(DeliveryRelay::class)->processSpace($space, 10);
    // Cancelling a retry does not retract the copy already accepted by the destination.
    expect(searchProjectionRows()->value('status'))->toBe('cancelled')
        ->and($sink->row($payload['document_id'])['kind'])->toBe('upsert');

    $options = ['projection' => 'PRJ-FORUM-SEARCH', '--space' => 'forum', '--id' => [$id], '--json' => true];
    expect(Artisan::call('chatom:repair', $options))->toBe(0);
    $manifest = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($manifest['drifted'])->toBe(1); // Visibility-only drift must be visible even when the local body is unchanged.
    $apply = [...$options, '--digest' => $manifest['digest'], '--apply' => true];
    expect(Artisan::call('chatom:repair', $apply))->toBe(0)
        ->and(Artisan::call('chatom:repair', $apply))->toBe(0);
    $delete = searchProjectionPayload($id, 'delete');
    expect(searchProjectionRows()->count())->toBe(2)->and($delete['revision'])->toBe(2)
        ->and($delete['document'])->toBe([])->and($delete['document_id'])->toBe($payload['document_id']);
    app(DeliveryRelay::class)->processSpace($space, 10);
    $retracted = ['kind' => $sink->row($payload['document_id'])['kind'], 'document' => $sink->row($payload['document_id'])['document']];
    $delayed = $sink->apply(new SearchProjectionMutation('test.search', $payload['document_id'], $space, null,
        $payload['generation'], $payload['revision'], ProjectionMutationKind::Upsert, $payload['document'], 'delayed-upsert'));
    expect($sink->row($payload['document_id'])['kind'])->toBe('delete')
        ->and($retracted)->toBe(['kind' => 'delete', 'document' => '[]'])
        ->and($delayed)->toBe(ProjectionWriteResult::Superseded);
    ConformanceProofControl::verify('tests/Integration/Outbox/DurableSearchProjectionTest.php::repairs already indexed public content after a channel becomes private even when the local body has no drift', 'outbox-search-projection/v1', ['manifest_drifted' => $manifest['drifted'],
        'rows' => searchProjectionRows()->count(), 'delete_revision' => $delete['revision'], 'delete_document' => $delete['document'],
        'same_document_id' => $delete['document_id'] === $payload['document_id'], 'retracted' => $retracted,
        'delayed_upsert' => $delayed->name, 'kind_after_delayed' => $sink->row($payload['document_id'])['kind'],
        'outcome' => $delayed === ProjectionWriteResult::Superseded ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});

it('automatically retracts indexed content in the channel privacy transaction and fences stale retries', function (bool $lostAcknowledgement): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $topic = ForumPortFixture::topic();
    $reply = ForumPortFixture::post($topic, 'public reply');
    $other = ForumPortFixture::topic('Unaffected channel');
    $id = (string) $topic->first_message_id;
    $payload = searchProjectionPayload($id);
    $original = searchProjectionRows()->where('payload', 'like', '%'.$id.'%')->first();
    $sink = app(AtomicSearchSink::class);
    $sink->loseResponse = $lostAcknowledgement;
    $space = SpaceId::from('forum');
    app(DeliveryRelay::class)->processSpace($space, 10);
    expect($sink->row($payload['document_id'])['kind'])->toBe('upsert');
    $keys = $sink->keys;
    // Retained external state must also cover sources missing from the local index.
    ForumSearchDocument::query()->whereKey($reply->getKey())->delete();
    ForumMessage::query()->whereKey($reply->getKey())->delete();

    $connection = app(SpaceTransactions::class)->connection($space);
    $connection->beginTransaction();
    $updated = app(Channels::class)->update(new UpdateChannel(ChannelId::from((string) $topic->channel_id),
        ActorRef::of('user', ForumPortFixture::OWNER), 1, space: $space, settings: ['private' => true]));
    $delete = searchProjectionPayload($id, 'delete');
    $deletion = searchProjectionRows()->where('payload', 'like', '%'.$id.'%')->orderByDesc('id')->first();
    expect(searchProjectionRows()->count())->toBe(5)
        ->and($delete['document'])->toBe([])->and($delete['revision'])->toBe(2)
        ->and($delete['document_id'])->toBe($payload['document_id'])
        ->and($deletion->source_id)->not->toBe($original->source_id)
        ->and($deletion->delivery_id)->not->toBe($original->delivery_id)
        ->and(searchProjectionPayload((string) $reply->getKey(), 'delete')['document'])->toBe([])
        ->and($sink->row($payload['document_id'])['kind'])->toBe('upsert')
        ->and($sink->keys)->toBe($keys)
        ->and(array_unique($this->sinkLevels))->toBe([0]);
    $connection->commit();

    $count = searchProjectionRows()->count();
    $noop = app(Channels::class)->update(new UpdateChannel($updated->id, ActorRef::of('user', ForumPortFixture::OWNER),
        $updated->revision, space: $space, settings: ['private' => true]));
    expect($noop->revision)->toBe($updated->revision)->and(searchProjectionRows()->count())->toBe($count);
    app(ForumSearchRebuilder::class)->applyOne(app(SpaceDefinitions::class)->get($space), $id);
    expect(searchProjectionRows()->count())->toBe($count);

    searchProjectionRows()->where('status', 'pending')->update(['available_at' => DeliveryClock::now($connection)]);
    app(DeliveryRelay::class)->processSpace($space, 10);
    expect(searchProjectionRows()->where('source_id', $original->source_id)->value('status'))
        ->toBe($lostAcknowledgement ? 'cancelled' : 'succeeded');
    expect($sink->row($payload['document_id'])['kind'])->toBe('delete')
        ->and($sink->row($payload['document_id'])['document'])->toBe('[]')
        ->and(searchProjectionRows()->where('source_id', $original->source_id)->value('payload'))->toBe($original->payload)
        ->and($sink->row(searchProjectionPayload((string) $other->first_message_id)['document_id'])['kind'])->toBe('upsert')
        ->and($sink->apply(new SearchProjectionMutation('test.search', $payload['document_id'], $space, null,
            $payload['generation'], $payload['revision'], ProjectionMutationKind::Upsert, $payload['document'], 'delayed-public-write')))
        ->toBe(ProjectionWriteResult::Superseded);
    $options = ['projection' => 'PRJ-FORUM-SEARCH', '--space' => 'forum', '--id' => [$id], '--json' => true];
    expect(Artisan::call('chatom:repair', $options))->toBe(0)
        ->and(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['drifted'])->toBe(0);
})->with(['acknowledged' => false, 'lost acknowledgement' => true]);

it('rolls back channel privacy and all tombstones when durable staging fails', function (): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $topic = ForumPortFixture::topic();
    $id = (string) $topic->first_message_id;
    $fail = true;
    DB::listen(static function (QueryExecuted $query) use (&$fail): void {
        if ($fail && str_contains($query->sql, 'search_projection_state') && str_starts_with(strtolower($query->sql), 'update')) {
            $fail = false;

            throw new RuntimeException('privacy staging failed');
        }
    });
    expect(fn () => app(Channels::class)->update(new UpdateChannel(ChannelId::from((string) $topic->channel_id),
        ActorRef::of('user', ForumPortFixture::OWNER), 1, space: SpaceId::from('forum'), settings: ['private' => true])))
        ->toThrow(RuntimeException::class, 'privacy staging failed');
    expect(ForumChannel::query()->findOrFail($topic->channel_id)->revision)->toBe(1)
        ->and(ForumChannel::query()->findOrFail($topic->channel_id)->settings['private'] ?? false)->toBeFalse()
        ->and(searchProjectionRows()->count())->toBe(1)
        ->and(searchProjectionPayload($id)['revision'])->toBe(1)->and($this->sinkLevels)->toBe([]);
});

it('retracts retained upserts across bounded batches without skipping rows changed during iteration', function (): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $topic = ForumPortFixture::topic();
    $space = SpaceId::from('forum');
    $connection = app(SpaceTransactions::class)->connection($space);
    $state = $connection->table('chatom_forum_search_projection_state')->first();
    // Retained state intentionally survives missing source rows; exercise the next 100-row page.
    $rows = [];
    for ($i = 0; $i < 101; $i++) {
        $rows[] = [...(array) $state, 'message_id' => (string) Str::uuid7()];
    }
    $connection->table('chatom_forum_search_projection_state')->insert($rows);
    app(Channels::class)->update(new UpdateChannel(ChannelId::from((string) $topic->channel_id),
        ActorRef::of('user', ForumPortFixture::OWNER), 1, space: $space, settings: ['private' => true]));
    expect($connection->table('chatom_forum_search_projection_state')->where('kind', 'upsert')->count())->toBe(0)
        ->and($connection->table('chatom_forum_search_projection_state')->where('revision', 2)->where('kind', 'delete')->count())->toBe(102)
        ->and(searchProjectionRows()->count())->toBe(103)->and($this->sinkLevels)->toBe([]);
});

it('inspects retained external upserts for hidden and missing sources without creating delivery debt', function (string $change): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $topic = ForumPortFixture::topic();
    $id = (string) $topic->first_message_id;

    if ($change === 'hidden') {
        ForumMessage::query()->whereKey($id)->update(['status' => 'hidden']);
    } else {
        ForumMessage::query()->whereKey($id)->delete();
        ForumSearchDocument::query()->whereKey($id)->delete();
    }
    $options = ['projection' => 'PRJ-FORUM-SEARCH', '--space' => 'forum', '--id' => [$id], '--json' => true];
    expect(Artisan::call('chatom:repair', $options))->toBe(0)
        ->and(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['drifted'])->toBe(1)
        ->and(searchProjectionRows()->count())->toBe(1)->and($this->sinkLevels)->toBe([]);
})->with(['hidden', 'missing']);

it('does not create search delivery debt for a public channel presentation update', function (): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $topic = ForumPortFixture::topic();
    app(Channels::class)->update(new UpdateChannel(ChannelId::from((string) $topic->channel_id),
        ActorRef::of('user', ForumPortFixture::OWNER), 1, space: SpaceId::from('forum'), name: 'Renamed'));
    expect(searchProjectionRows()->count())->toBe(1)
        ->and(searchProjectionPayload((string) $topic->first_message_id)['revision'])->toBe(1);
});

it('keeps disabled external indexing inert on channel privacy changes', function (): void {
    $topic = ForumPortFixture::topic();
    app(Channels::class)->update(new UpdateChannel(ChannelId::from((string) $topic->channel_id),
        ActorRef::of('user', ForumPortFixture::OWNER), 1, space: SpaceId::from('forum'), settings: ['private' => true]));
    expect(searchProjectionRows()->count())->toBe(0)->and($this->sinkLevels)->toBe([])
        ->and(ForumSearchDocument::query()->whereKey($topic->first_message_id)->value('body_text'))->toBe('first');
});

it('orders Forum-owned votes and accepted answers with its own sequence when message revision is unchanged', function (): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $topic = ForumPortFixture::topic();
    $message = ForumMessage::query()->findOrFail($topic->first_message_id);
    $channel = PortInputs::channel(ForumChannel::query()->findOrFail($topic->channel_id));
    $actor = new TestActor(ForumPortFixture::MEMBER);
    app(ForumOperations::class)->run(ForumPlugin::CAST_VOTE, $actor, new CastVoteCommand(PortInputs::message($message), $channel, $actor, 1));
    $owner = new TestActor(ForumPortFixture::OWNER);
    app(ForumOperations::class)->run(ForumPlugin::ACCEPT_ANSWER, $owner, new AcceptAnswerCommand($topic, $channel, (string) $message->getKey(), $owner));
    $payloads = searchProjectionRows()->orderBy('id')->get()->map(fn ($row) => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR));
    expect($payloads->pluck('revision')->all())->toBe([1, 2, 3])
        ->and($payloads->pluck('message_revision')->unique()->all())->toBe([1])
        ->and($payloads[1]['document']['score'])->toBe(1)->and($payloads[2]['document']['accepted'])->toBeTrue();
    $claims = array_values(array_filter(app(DeliveryLeases::class)->claim(SpaceId::from('forum'), 10),
        static fn (DeliveryClaim $claim): bool => $claim->record->key === 'core.search'));
    expect($claims)->toHaveCount(3);
    foreach ([$claims[2], $claims[0], $claims[1]] as $claim) {
        app()->make(SearchProjectionDelivery::class, ['claim' => $claim])->deliver($claim->record);
    }
    $destination = ['revision' => $this->sink->row($payloads[2]['document_id'])['revision'],
        'accepted' => json_decode($this->sink->row($payloads[2]['document_id'])['document'], true)['accepted']];
    expect($this->sink->row($payloads[2]['document_id'])['revision'])->toBe(3)
        ->and(json_decode($this->sink->row($payloads[2]['document_id'])['document'], true)['accepted'])->toBeTrue();
    $count = searchProjectionRows()->count();
    app(ForumSearchRebuilder::class)->applyOne(app(SpaceDefinitions::class)->get(SpaceId::from('forum')), (string) $message->getKey());
    expect(searchProjectionRows()->count())->toBe($count);
    ConformanceProofControl::verify('tests/Integration/Outbox/DurableSearchProjectionTest.php::orders Forum-owned votes and accepted answers with its own sequence when message revision is unchanged', 'outbox-search-projection/v1', ['revisions' => $payloads->pluck('revision')->all(),
        'message_revisions' => $payloads->pluck('message_revision')->unique()->values()->all(),
        'vote_score' => $payloads[1]['document']['score'], 'answer_accepted' => $payloads[2]['document']['accepted'],
        'claims' => count($claims), 'destination' => $destination, 'rows_before_repair' => $count, 'rows_after_repair' => searchProjectionRows()->count(),
        'outcome' => $destination['revision'] === 3 ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});

it('dead letters an equal-version content conflict instead of overwriting the destination', function (): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $topic = ForumPortFixture::topic();
    $payload = searchProjectionPayload((string) $topic->first_message_id);
    $sink = app(AtomicSearchSink::class);
    $sink->apply(new SearchProjectionMutation('test.search', $payload['document_id'], SpaceId::from('forum'), null,
        1, 1, ProjectionMutationKind::Upsert, ['body' => 'conflicting destination data'], 'other-write'));
    app(DeliveryRelay::class)->processSpace(SpaceId::from('forum'), 10);
    expect(searchProjectionRows()->value('status'))->toBe('dead')
        ->and(searchProjectionRows()->value('last_error_code'))->toBe('SEARCH_PROJECTION_CONTENT_CONFLICT')
        ->and($sink->row($payload['document_id'])['document'])->toBe('{"body":"conflicting destination data"}');
});

it('repairs deleted and newly private sources to stable tombstones without republishing their bodies', function (string $change): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $topic = ForumPortFixture::topic();
    $id = (string) $topic->first_message_id;
    match ($change) {
        'deleted' => ForumMessage::query()->whereKey($id)->delete(),
        'private' => ForumChannel::query()->whereKey($topic->channel_id)->update(['settings' => ['private' => true]]),
    };
    $space = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));
    app(ForumSearchRebuilder::class)->applyOne($space, $id);
    app(ForumSearchRebuilder::class)->applyOne($space, $id);
    $payload = searchProjectionPayload($id, 'delete');
    expect(searchProjectionRows()->count())->toBe(2)->and($payload['document'])->toBe([]);
    app(DeliveryRelay::class)->processSpace($space->spaceId(), 10);
    expect($this->sink->row($payload['document_id'])['kind'])->toBe('delete');
})->with(['deleted', 'private']);

it('repairs from authoritative rows without publishing hidden bodies or creating repeated delivery debt', function (): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $topic = ForumPortFixture::topic();
    $message = ForumMessage::query()->findOrFail($topic->first_message_id);
    $owner = new TestActor(ForumPortFixture::OWNER);
    $channel = PortInputs::channel(ForumChannel::query()->findOrFail($topic->channel_id));
    app(ForumOperations::class)->run(ForumPlugin::HIDE_POST, $owner,
        new HidePostCommand(PortInputs::message($message), $channel, $owner, 1));
    $delete = searchProjectionPayload((string) $message->getKey(), 'delete');
    expect($delete['document'])->toBe([])->and($delete['revision'])->toBe(2);
    ForumSearchDocument::query()->whereKey($message->getKey())->update(['body_text' => 'stale damaged projection']);
    $repair = app(ForumSearchRebuilder::class);
    $space = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));
    $repair->applyOne($space, (string) $message->getKey());
    $repair->applyOne($space, (string) $message->getKey());
    expect(searchProjectionRows()->count())->toBe(2)->and(ForumSearchDocument::query()->whereKey($message->getKey())->value('body_text'))->toBe('first');
    app(DeliveryRelay::class)->processSpace($space->spaceId(), 10);
    expect($this->sink->row($delete['document_id'])['kind'])->toBe('delete');
    app(ForumOperations::class)->run(ForumPlugin::RESTORE_POST, $owner,
        new RestorePostCommand(PortInputs::message($message->fresh()), $channel, $owner, 2));
    $restored = searchProjectionPayload((string) $message->getKey());
    expect($restored['revision'])->toBe(3)->and($restored['document_id'])->toBe($delete['document_id']);
    app(DeliveryRelay::class)->processSpace($space->spaceId(), 10);
    expect($this->sink->row($delete['document_id'])['kind'])->toBe('upsert');
});

it('fences a search snapshot purged after its final visibility query', function (): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    $topic = ForumPortFixture::topic();
    $id = (string) $topic->first_message_id;
    $purged = false;
    $checks = 0;
    DB::listen(static function (QueryExecuted $query) use ($id, &$purged, &$checks): void {
        if (! $purged && str_starts_with(strtolower($query->sql), 'select exists')
            && str_contains($query->sql, (new ForumMessage)->getTable()) && in_array($id, $query->bindings, true)) {
            $checks++;

            if ($checks === 2) {
                $purged = true;
                app(MessageService::class)->purge(ForumMessage::query()->findOrFail($id));
            }
        }
    });
    app(DeliveryRelay::class)->processSpace(SpaceId::from('forum'), 100);
    expect($purged)->toBeTrue()->and($this->sink->keys)->toBe([])
        ->and(ForumMessage::query()->whereKey($id)->exists())->toBeFalse();
});

it('purges captured search documents while the local projection cascades and content-free identities survive', function (): void {
    ChatomConfig::set('chatom.search_projection.destination', 'test.search');
    app(SpaceTransactions::class)->connection(SpaceId::from('forum'))->getSchemaBuilder()->enableForeignKeyConstraints();
    $topic = ForumPortFixture::topic();
    $id = (string) $topic->first_message_id;
    $rows = searchProjectionRows()->where('payload->message_id', $id);
    expect($rows->count())->toBeGreaterThan(0)->and($rows->value('payload'))->toContain('first')
        ->and(ForumSearchDocument::query()->whereKey($id)->exists())->toBeTrue();
    $hashes = (clone $rows)->pluck('content_hash', 'delivery_id')->all();
    $deliveryIds = array_keys($hashes);
    app(MessageService::class)->purge(ForumMessage::query()->findOrFail($id));
    $closed = searchProjectionRows()->whereIn('delivery_id', $deliveryIds);
    expect(ForumSearchDocument::query()->whereKey($id)->exists())->toBeFalse()
        ->and((clone $closed)->pluck('payload')->map(fn ($payload) => json_decode($payload, true, flags: JSON_THROW_ON_ERROR))->all())->toBe(array_fill(0, count($deliveryIds), []))
        ->and((clone $closed)->where('status', 'cancelled')->count())->toBe(count($deliveryIds))
        ->and((clone $closed)->pluck('content_hash', 'delivery_id')->all())->toBe($hashes);
});
