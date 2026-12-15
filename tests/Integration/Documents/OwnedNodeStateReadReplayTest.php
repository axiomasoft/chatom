<?php

declare(strict_types=1);

use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\NodeStateKey;
use Chatom\Documents\NodeDefinition;
use Chatom\Documents\Testing\DocumentTesting;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\MessageViewerProjection;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Messages\Internal\MessageExtensionResolver;
use Chatom\Messages\Models\Message;
use Chatom\Poll\Internal\Persistence\PollStateStore;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Documents\SharedViewerProjector;
use Chatom\Tests\Support\Composition\PollStateFixture as Poll;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(DatabaseMigrations::class);

it('refuses an owner model connection differing from the originating space before SQL', function (): void {
    $message = Poll::message();
    $space = SpaceId::from('default');
    $key = new NodeStateKey($space, $message->id, 'chatom.poll', 'same');
    expect(app(PollStateStore::class)->exists($key))->toBeTrue();
    config(['database.connections.p25_owner_other' => DB::connection()->getConfig()]);
    DB::connection('p25_owner_other')->setPdo(DB::connection()->getPdo());
    DB::connection('p25_owner_other')->setReadPdo(DB::connection()->getReadPdo());
    $schema = app(SchemaSpaceResolver::class)->resolve('default');
    $wrong = new SchemaSpace(...array_replace(get_object_vars($schema), ['connection' => 'p25_owner_other']));
    $resolver = new class($wrong) implements SchemaSpaceResolver
    {
        public function __construct(private SchemaSpace $space) {}

        public function resolve(?string $spaceId = null): SchemaSpace
        {
            return $this->space;
        }
    };
    $store = new PollStateStore($resolver, app(MessageReadLocks::class), app(SpaceTransactions::class));
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(fn () => $store->exists($key))->toThrow(LogicException::class, 'connection differs')
        ->and(DB::getQueryLog())->toBe([]);
});

it('calls a viewer projector once per page across its node slugs and skips future versions', function (): void {
    $projector = SharedViewerProjector::class;
    $projector::$calls = 0;
    foreach (['test.one', 'test.two'] as $slug) {
        DocumentTesting::register(NodeDefinition::make($slug)->interactive($projector));
    }
    $message = Poll::message();
    $document = ['type' => 'doc', 'content' => []];
    foreach (['one', 'two'] as $name) {
        $document['content'][] = ['type' => 'extension', 'attrs' => ['ext' => 'test.'.$name, 'instanceId' => $name, 'version' => 1, 'data' => []]];
    }
    Message::query()->findOrFail($message->id->value)->update(['content' => $document]);
    $space = SpaceId::from('default');
    $snapshots = app(MessageSnapshotReader::class)->findMany($space, [$message->id]);
    $states = app(MessageViewerProjection::class)->forPage($space, Poll::actor(), $snapshots);
    expect($projector::$calls)->toBe(1)
        ->and($states[$message->id->value]->data['one']['one']['viewer'])->toBe(Poll::A)
        ->and($states[$message->id->value]->data['two']['two']['viewer'])->toBe(Poll::A);
    foreach ($document['content'] as &$node) {
        $node['attrs']['version'] = 99;
    }
    unset($node);
    Message::query()->findOrFail($message->id->value)->update(['content' => $document]);
    app(MessageViewerProjection::class)->forPage($space, Poll::actor(), app(MessageSnapshotReader::class)->findMany($space, [$message->id]));
    expect($projector::$calls)->toBe(1);
});

it('reads current Poll tallies and isolated viewer overlays for reused instance IDs without lazy relations', function (): void {
    Model::preventLazyLoading();

    try {
        $first = Poll::message();
        $second = Poll::message();
        Poll::act($first, ['A', 'B'], 'first');
        Poll::act($second, 'B', 'second', Poll::B);
        $space = SpaceId::from('default');
        $snapshots = app(MessageSnapshotReader::class)->findMany($space, [$first->id, $second->id]);
        $shared = app(MessageExtensionResolver::class)->resolveMany(Message::query()->whereKey([$first->id->value, $second->id->value])->get());
        expect($shared[$first->id->value][0]->data['totalVotes'])->toBe(2)
            ->and($shared[$second->id->value][0]->data['totalVotes'])->toBe(1);
        $history = app(ViewerMessageReader::class)->history(new ViewerMessageHistory(
            $space, $first->channel, Poll::actor(), limit: 20,
        ));
        expect($history->items[0]->nodes[0]->data['totalVotes'])->toBe(2);
        $a = app(MessageViewerProjection::class)->forPage($space, Poll::actor(), $snapshots);
        $b = app(MessageViewerProjection::class)->forPage($space, Poll::actor(Poll::B), $snapshots);
        expect($a[$first->id->value]->data['poll']['same']['option_ids'])->toBe(['A', 'B'])
            ->and($b[$second->id->value]->data['poll']['same']['option_ids'])->toBe(['B'])
            ->and($a[$second->id->value]->data ?? [])->not->toHaveKey('poll')
            ->and($b[$first->id->value]->data ?? [])->not->toHaveKey('poll');
    } finally {
        Model::preventLazyLoading(false);
    }
});

it('replays multiselect receipts with current state and no ballot mutation or new event', function (): void {
    $message = Poll::message();
    Poll::act($message, ['A', 'B'], 'replay');
    $ballots = DB::table('chatom_poll_votes')->orderBy('id')->get()->all();
    $events = DB::table('chatom_outbox')->count();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $replay = Poll::act($message, ['A', 'B'], 'replay');
    expect(DB::table('chatom_poll_votes')->orderBy('id')->get()->all())->toEqual($ballots)
        ->and(DB::table('chatom_outbox')->count())->toBe($events)
        ->and(array_filter($queries, static fn (string $sql): bool => preg_match('/^(insert|update|delete).*poll/i', $sql) === 1))->toBe([]);
    Poll::act($message, 'A', 'other', Poll::B);
    $current = Poll::act($message, ['A', 'B'], 'replay');
    expect($current)->not->toEqual($replay)->and($current->data['totalVotes'])->toBe(3);
});

it('keeps Poll accumulated state through body edits remove-all and transactional rollback', function (): void {
    $message = Poll::message();
    Poll::act($message, ['A', 'B'], 'vote');
    $data = DB::table('chatom_polls')->where('message_id', $message->id->value)->value('data');
    app(Messages::class)->edit(new EditMessage($message->id, Poll::actor(), Poll::document(), $message->revision));
    expect(DB::table('chatom_polls')->where('message_id', $message->id->value)->value('data'))->toBe($data);
    $current = app(Messages::class)->find(new FindMessage($message->id));
    DB::beginTransaction();
    app(Messages::class)->edit(new EditMessage($message->id, Poll::actor(), MessageDocument::fromPlainText('removed'), $current->revision));
    expect(DB::table('chatom_polls')->where('message_id', $message->id->value)->count())->toBe(0);
    DB::rollBack();
    expect(DB::table('chatom_polls')->where('message_id', $message->id->value)->value('data'))->toBe($data);
    app(Messages::class)->edit(new EditMessage($message->id, Poll::actor(), MessageDocument::fromPlainText('removed'), $current->revision));
    expect(DB::table('chatom_polls')->where('message_id', $message->id->value)->count())->toBe(0);
});

it('preserves scalar list and null Poll action semantics including no-op and close', function (): void {
    $single = Poll::message(false);
    Poll::act($single, 'A', 'a');
    $before = DB::table('chatom_outbox')->count();
    Poll::act($single, 'A', 'same');
    expect(DB::table('chatom_outbox')->count())->toBe($before);
    expect(fn () => Poll::act($single, null, 'invalid'))->toThrow(ValidationException::class);
    Poll::act($single, null, 'close', action: 'close');
    expect(fn () => Poll::act($single, 'B', 'closed'))->toThrow(ValidationException::class);
});

it('uses snapshot configuration and preserves no-op votes with unsorted option IDs on JSON databases', function (): void {
    $message = Poll::message(false);
    $document = Poll::document(false)->toArray();
    $document['content'][0]['attrs']['data']['options'] = [['id' => 'Z', 'label' => 'Zebra'], ['id' => 'A', 'label' => 'Apple']];
    app(Messages::class)->edit(new EditMessage($message->id, Poll::actor(), MessageDocument::fromArray($document), $message->revision));
    Poll::act($message, 'Z', 'first-z');
    $events = DB::table('chatom_outbox')->count();
    $row = DB::table('chatom_polls')->where('message_id', $message->id->value)->first();
    Poll::act($message, 'Z', 'same-z');
    expect(DB::table('chatom_outbox')->count())->toBe($events)
        ->and(DB::table('chatom_polls')->where('message_id', $message->id->value)->first())->toEqual($row);
});

it('reduces current Poll ballots in bounded locked chunks during mutation', function (): void {
    $message = Poll::message(false);
    $poll = DB::table('chatom_polls')->where('message_id', $message->id->value)->first();
    $rows = [];
    for ($n = 0; $n < 501; $n++) {
        $rows[] = ['id' => (string) Str::uuid(), 'poll_instance_id' => $poll->id,
            'actor_type' => 'user', 'actor_id' => 'fixture-'.$n, 'option_id' => 'A', 'created_at' => now()];
    }
    DB::table('chatom_poll_votes')->insert($rows);
    $chunks = [];
    DB::listen(function ($query) use (&$chunks): void {
        if (str_contains($query->sql, 'chatom_poll_votes') && str_contains(strtolower($query->sql), 'limit 500')) {
            $chunks[] = $query->sql;
        }
    });
    $result = Poll::act($message, 'B', 'bounded');
    expect($result->data['totalVotes'])->toBe(502)->and($result->data['tallies'])->toBe(['A' => 501, 'B' => 1])
        ->and($chunks)->toHaveCount(2);
});

it('denies receipt replay after a Poll becomes hidden deleted or missing', function (string $state): void {
    $message = Poll::message();
    Poll::act($message, ['A'], 'vote');
    match ($state) {
        'hidden' => DB::table('chatom_messages')->where('id', $message->id->value)->update(['status' => 'hidden']),
        'deleted' => Message::query()->findOrFail($message->id->value)->delete(),
        'missing' => Message::query()->findOrFail($message->id->value)->forceDelete(),
    };
    expect(fn () => Poll::act($message, ['A'], 'vote'))->toThrow(ChatomException::class);
})->with(['hidden', 'deleted', 'missing']);

it('replays real Poll state committed after an older transaction snapshot using current locked owner reads', function (): void {
    $message = Poll::message();
    Poll::act($message, ['A'], 'receipt');
    DB::beginTransaction();
    DB::table('chatom_polls')->where('message_id', $message->id->value)->first();
    $data = json_encode(['tallies' => ['A' => 42, 'B' => 0], 'totalVotes' => 42], JSON_THROW_ON_ERROR);

    if (DB::getDriverName() === 'sqlite') {
        DB::table('chatom_polls')->where('message_id', $message->id->value)->update(['data' => $data]);
    } else {
        config(['database.connections.p25_poll_current' => DB::connection()->getConfig()]);
        DB::connection('p25_poll_current')->table('chatom_polls')->where('message_id', $message->id->value)->update(['data' => $data]);
    }

    try {
        expect(Poll::act($message, ['A'], 'receipt')->data['totalVotes'])->toBe(42);
    } finally {
        DB::rollBack();
        DB::purge('p25_poll_current');
    }
});

it('bounds Poll page queries by owner batches and issues no owner SQL for plain or opaque nodes', function (): void {
    $message = Poll::message();
    $model = Message::query()->findOrFail($message->id->value);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        if (str_contains($query->sql, 'chatom_polls') && str_starts_with(strtolower($query->sql), 'select')) {
            $queries[] = $query->sql;
        }
    });
    foreach ([1, 50, 100] as $size) {
        $page = [];
        for ($n = 0; $n < $size; $n++) {
            $copy = clone $model;
            $copy->setAttribute('id', (string) Str::uuid());
            $page[] = $copy;
        }
        $queries = [];
        app(MessageExtensionResolver::class)->resolveMany($page);
        expect($queries)->toHaveCount(1);
    }
    $plain = clone $model;
    $plain->setAttribute('content', MessageDocument::fromPlainText('plain')->toArray());
    $queries = [];
    app(MessageExtensionResolver::class)->resolveMany([$plain]);
    expect($queries)->toBe([]);
    $opaque = $model->content;
    $opaque['content'][0]['attrs']['version'] = 99;
    $plain->setAttribute('content', $opaque);
    app(MessageExtensionResolver::class)->resolveMany([$plain]);
    expect($queries)->toBe([]);
});

it('rolls back real Poll ballots shared state and receipt with the caller transaction', function (): void {
    $message = Poll::message();
    $before = DB::table('chatom_polls')->where('message_id', $message->id->value)->value('data');
    expect(fn () => DB::transaction(function () use ($message): void {
        Poll::act($message, ['A', 'B'], 'rollback');

        throw new RuntimeException('rollback owner');
    }))->toThrow(RuntimeException::class, 'rollback owner');
    expect(DB::table('chatom_poll_votes')->count())->toBe(0)
        ->and(DB::table('chatom_polls')->where('message_id', $message->id->value)->value('data'))->toBe($before);
    Poll::act($message, ['A', 'B'], 'rollback');
    expect(DB::table('chatom_poll_votes')->count())->toBe(2);
});
