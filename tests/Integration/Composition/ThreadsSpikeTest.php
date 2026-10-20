<?php

declare(strict_types=1);

use Acme\Board\BoardPlugin;
use Acme\Board\BoardServiceProvider;
use Acme\Board\Data\CreateTopic;
use Acme\Board\Data\TopicOpened;
use Acme\Threads\Contracts\ThreadTree;
use Acme\Threads\Data\ThreadNode;
use Acme\Threads\Internal\Persistence\ThreadNodes;
use Acme\Threads\ThreadsPlugin;
use Acme\Threads\ThreadsServiceProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Errors\Enums\ErrorCategory;
use Chatom\Http\Internal\Contract\ErrorStatus;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Operations\Contracts\Operations;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Plugins;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Testkit\PipelineTesting;
use Chatom\Tests\Arch\Support\PackageGraph;
use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Chatom\Tests\Support\Schema\SchemaDump;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

pest()->group('shared-baseline');

/*
 * The comments-readiness spike: two fixture packages written against #[Api] and #[Spi] types only stand in for the
 * future comments package and for a forum-like package that adopts it. `acme-threads` owns a reply tree over the
 * messages of any channel type its host lists; `acme-board` owns a channel type, a space and an operation, and from its
 * next minor release discusses its topics through the threads package.
 *
 * One installation is walked through the adoption: the board runs and is filled while its space has not switched the
 * threads capability on (the threads package is installed but applies to no space, as it would be after a composer
 * update that has not yet been followed by the minor release), the minor release is then switched on, and the threads
 * tables, the integration table and the nodes of the old messages appear without a line of the board's historical
 * schema changing. ADR-0010 lists the requirements (a)-(h) this proves.
 */
const SPIKE_SPACE = 'board';
const SPIKE_PROJECTION = 'PRJ-ACME-THREADS-NODES';
const SPIKE_USER = '7';

/** The stage that makes a send fail in Record, after the threads node of the message was written in Project. */
final class SpikeFailingRecord implements Stage
{
    public function handle(OperationContext $context): void
    {
        $command = $context->command();

        if ($command instanceof MessagePipeData && $command->body() === 'boom') {
            throw new RuntimeException('Record failed.');
        }
    }
}

function spikeRegistryTable(): string
{
    return app(CompiledSchema::class)->space('default')->table('schema_registry');
}

function spikeSpace(): Space
{
    return app(SpaceDefinitions::class)->get(SpaceId::from(SPIKE_SPACE));
}

function spikeTable(string $logical): string
{
    return spikeSpace()->table($logical);
}

/** Registers the packages and compiles them over the running application, as the provider discovery of a host does. */
function spikeInstall(string $strategy): void
{
    app()->instance('chatom.plugins', [...Plugins::registered(app()), BoardPlugin::class, ThreadsPlugin::class]);
    app()->register(ThreadsServiceProvider::class);
    app()->register(BoardServiceProvider::class);
    ChatomConfig::override(['acme-board.id_strategy' => $strategy, 'acme-board.threads' => false, 'acme-threads.channel_types' => []]);
}

/** The minor release of the board: it discusses its topics through the threads package. */
function spikeUpgrade(): void
{
    ChatomConfig::override(['acme-board.threads' => true, 'acme-threads.channel_types' => [BoardPlugin::TYPE]]);
}

/** @return array{int, string} exit code and output of chatom:schema:sync followed by migrate */
function spikeMigrate(): array
{
    app()->instance(SchemaPaths::class, new SchemaPaths(test()->directory));
    app('migrator')->path(test()->directory);

    $sync = Artisan::call('chatom:schema:sync');
    $migrate = Artisan::call('migrate');

    return [$sync | $migrate, Artisan::output()];
}

/** @return list<string> migration names of the chatom steps in the journal */
function spikeJournal(): array
{
    return array_values(array_filter(
        DB::table('migrations')->orderBy('migration')->pluck('migration')->all(),
        static fn (string $name): bool => preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_chatom_/', $name) === 1,
    ));
}

function spikeActor(): ActorRef
{
    return ActorRef::of('user', SPIKE_USER);
}

function spikeTopic(string $title, string $reference): string
{
    $result = app(Operations::class)->run(BoardPlugin::CREATE_TOPIC, SpaceId::from(SPIKE_SPACE), spikeActor(), new CreateTopic($title, $reference));

    return $result->fact(TopicOpened::class)?->channelId ?? throw new RuntimeException('The topic was not opened.');
}

function spikeSend(string $channel, string $body, ?string $parent = null, ?string $key = null): string
{
    $command = new SendMessage(
        channel: ChannelId::from($channel),
        sender: spikeActor(),
        content: MessageDocument::fromPlainText($body),
        space: SpaceId::from(SPIKE_SPACE),
        clientMessageId: $key,
        parent: $parent === null ? null : MessageId::from($parent),
    );

    return app(Messages::class)->send($command)->message->id->value;
}

/** @return array<string, object> stored nodes by message id */
function spikeNodes(): array
{
    $nodes = [];

    foreach (DB::table(spikeTable('acme_thread_nodes'))->orderBy('path')->get() as $row) {
        $nodes[(string) $row->message_id] = $row;
    }

    return $nodes;
}

/** @return list<string> the ids of a subtree page, in the order the port answered */
function spikeIds(array $nodes): array
{
    return array_map(static fn (ThreadNode $node): string => $node->messageId, $nodes);
}

/** @return list<string> the ids of the whole subtree, read in keyset pages of $size */
function spikePaged(string $root, int $size): array
{
    $tree = app(ThreadTree::class);
    $all = [];
    $after = null;

    do {
        $page = $tree->subtree(SpaceId::from(SPIKE_SPACE), $root, $after, $size);
        array_push($all, ...spikeIds($page));
        $after = $page === [] ? null : $page[array_key_last($page)]->path;
    } while (count($page) === $size);

    return $all;
}

/** @return array{pages: int, drifted: int, applied: int, ids: list<string>} */
function spikeRepair(int $limit = 4): array
{
    $totals = ['pages' => 0, 'drifted' => 0, 'applied' => 0, 'ids' => []];
    $cursor = null;

    do {
        $options = ['projection' => SPIKE_PROJECTION, '--space' => SPIKE_SPACE, '--scan' => true, '--limit' => $limit, '--json' => true];

        if ($cursor !== null) {
            $options['--cursor'] = $cursor;
        }
        expect(Artisan::call('chatom:repair', $options))->toBe(0);
        $page = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $totals['pages']++;
        $totals['drifted'] += $page['drifted'];
        array_push($totals['ids'], ...$page['ids']);

        if ($page['drifted'] > 0) {
            $apply = Artisan::call('chatom:repair', [
                'projection' => SPIKE_PROJECTION, '--space' => SPIKE_SPACE, '--id' => $page['ids'], '--digest' => $page['digest'],
                '--apply' => true, '--json' => true,
            ]);
            expect($apply)->toBe(0);
            $totals['applied'] += json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['extra']['applied'];
        }
        $cursor = $page['extra']['scan']['next_cursor'];
    } while ($cursor !== null);

    return $totals;
}

function spikeSegment(int $position): string
{
    return ThreadNodes::segment($position);
}

it('keeps the fixture packages on the public surface: the board imports only core and the threads contracts, the threads only core', function (): void {
    $graph = PackageGraph::forRoots('tests/Fixtures/Packages');
    $allowlist = require dirname(__DIR__, 2).'/Arch/package-graph-allowlist.php';
    $mine = static fn (array $violations): array => array_values(array_filter($violations, static fn (string $line): bool => str_contains($line, 'tests/Fixtures/Packages/')));

    expect($graph->edges())->toMatchArray(['acme-board' => ['acme-threads', 'core'], 'acme-threads' => ['core']])
        ->and($mine($graph->violations($allowlist)))->toBe([]);

    // The check sees these files: a deep import of the neighbour, and a back edge, are reported.
    $overlay = [
        'tests/Fixtures/Packages/acme-board/src/Reach.php' => "<?php\nnamespace Acme\\Board;\nuse Acme\\Threads\\Internal\\Persistence\\ThreadNodes;\nuse Acme\\Threads\\ThreadsPlugin;\nfinal class Reach { public ThreadNodes \$nodes; public const ID = 'acme.threads'; }\n",
        'tests/Fixtures/Packages/acme-threads/src/Reach.php' => "<?php\nnamespace Acme\\Threads;\nuse Acme\\Board\\BoardPlugin;\nfinal class Reach { public const T = BoardPlugin::TYPE; }\n",
    ];
    $found = $mine(PackageGraph::forRoots('tests/Fixtures/Packages', $overlay)->violations($allowlist));

    expect(implode("\n", $found))
        ->toContain('PKG-GRAPH-2 owner=acme-board tests/Fixtures/Packages/acme-board/src/Reach.php:3 foreign Internal type Acme\\Threads\\Internal\\Persistence\\ThreadNodes')
        ->toContain('PKG-GRAPH-2 owner=acme-board tests/Fixtures/Packages/acme-board/src/Reach.php:4 type Acme\\Threads\\ThreadsPlugin of acme-threads is not #[Api]/#[Spi]')
        ->toContain('PKG-GRAPH-6 owner=acme-board tests/Fixtures/Packages/acme-board/src/Reach.php')
        ->toContain('PKG-GRAPH-1 owner=acme-threads tests/Fixtures/Packages/acme-threads/src/Reach.php');
})->group('database-free');

describe('adoption of a populated installation', function (): void {
    beforeEach(function (): void {
        Harness::migrateApplication();
        $this->baseline = app(CompiledSchema::class);
        $this->plugins = Plugins::registered(app());
        $this->config = [
            'acme-board' => config('acme-board'), 'acme-threads' => config('acme-threads'),
        ];
        $this->directory = sys_get_temp_dir().'/chatom-threads-spike-'.getmypid().'-'.bin2hex(random_bytes(4));
    });

    afterEach(function (): void {
        // The board space is the test's own: its tables, journal rows and registry rows go first, while the graph that
        // describes them is still compiled.
        $connection = DB::connection('testing');
        SchemaDump::dropPrefixed($connection, SPIKE_SPACE.'_');
        DB::table('migrations')->where('migration', 'like', '%_chatom_'.SPIKE_SPACE.'_%')->delete();
        DB::table(spikeRegistryTable())->where('space', SPIKE_SPACE)->delete();
        app()->instance('chatom.plugins', $this->plugins);
        ChatomConfig::override(['acme-board' => $this->config['acme-board'], 'acme-threads' => $this->config['acme-threads']]);
        app()->instance(CompiledSchema::class, $this->baseline);
        (new Filesystem)->deleteDirectory($this->directory);
        Harness::resetApplication();
    });

    it('adopts a populated board installation into reply trees without touching what it had', function (string $strategy): void {
        // (1) The board runs on its own, with a space of its own, and is filled: two topics, replies up to three levels deep.
        spikeInstall($strategy);
        [$code] = spikeMigrate();
        $space = spikeSpace();

        expect($code)->toBe(0)
            ->and($space->idStrategyKey())->toBe($strategy)
            ->and(Schema::hasTable(spikeTable('acme_board_topics')))->toBeTrue()
            ->and(Schema::hasTable(spikeTable('acme_thread_nodes')))->toBeFalse()
            ->and(Schema::hasTable(spikeTable('acme_thread_subjects')))->toBeFalse()
            ->and(Schema::hasTable(spikeTable('acme_board_topic_threads')))->toBeFalse()
            ->and(DB::table(spikeRegistryTable())->where('space', SPIKE_SPACE)->whereIn('component', ['acme_threads', 'acme_board_threads'])->count())->toBe(0);

        $a = spikeTopic('Topic A', 'post:1');
        $b = spikeTopic('Topic B', 'post:2');
        $a1 = spikeSend($a, 'A1');
        $a2 = spikeSend($a, 'A2');
        $a1a = spikeSend($a, 'A1.a', $a1);
        $a2a = spikeSend($a, 'A2.a', $a2);
        $a1b = spikeSend($a, 'A1.b', $a1);
        $a1ax = spikeSend($a, 'A1.a.x', $a1a);
        $a1axy = spikeSend($a, 'A1.a.x.y', $a1ax);
        $b1 = spikeSend($b, 'B1');
        $b1a = spikeSend($b, 'B1.a', $b1);
        $old = [$a1, $a2, $a1a, $a2a, $a1b, $a1ax, $a1axy, $b1, $b1a];
        $journalBefore = spikeJournal();
        $migrationsBefore = DB::table('migrations')->count();

        expect(DB::table(spikeTable('acme_board_topics'))->count())->toBe(2)
            ->and(DB::table(spikeTable('messages'))->count())->toBe(count($old));

        // (2) The minor release is switched on: sync and migrate create the threads tables and the integration table in the
        // board space and nothing else; the journal rows of every earlier component stay.
        spikeUpgrade();
        [$code] = spikeMigrate();
        $added = array_values(array_diff(spikeJournal(), $journalBefore));

        expect($code)->toBe(0)
            ->and(array_diff($journalBefore, spikeJournal()))->toBe([])
            ->and(DB::table('migrations')->count())->toBe($migrationsBefore + 3)
            ->and($added)->toHaveCount(3)
            ->and(implode(' ', $added))->toContain('_chatom_board_acme_threads_create_acme_thread_subjects')
            ->toContain('_chatom_board_acme_threads_create_acme_thread_nodes')
            ->toContain('_chatom_board_acme_board_threads_create_acme_board_topic_threads')
            ->and(Schema::hasTable(spikeTable('acme_thread_subjects')))->toBeTrue()
            ->and(Schema::hasTable(spikeTable('acme_thread_nodes')))->toBeTrue()
            ->and(Schema::hasTable(spikeTable('acme_board_topic_threads')))->toBeTrue()
            ->and(Schema::hasTable('chatom_acme_thread_nodes'))->toBeFalse()
            ->and(Schema::hasTable('chatom_acme_thread_subjects'))->toBeFalse()
            ->and(DB::table(spikeTable('acme_thread_nodes'))->count())->toBe(0);

        // Nothing is left to write: a second sync finds every file of every component in place.
        Artisan::call('chatom:schema:sync', ['--json' => true]);
        $sync = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        expect($sync['counts']['written'])->toBe(0)
            ->and($sync['counts']['conflict'])->toBe(0);

        $registry = DB::table(spikeRegistryTable())->where('space', SPIKE_SPACE)->where('component', 'acme_board_threads')->first();

        expect($registry)->not->toBeNull()
            ->and(json_decode($registry->depends_on, true))->toBe(['core', 'acme_threads', 'acme_board'])
            ->and(json_decode($registry->tables, true))->toBe([spikeTable('acme_board_topic_threads')]);

        // A reply that arrives before the rebuild finds its ancestors without nodes: the stage writes them with its own.
        $tree = app(ThreadTree::class);
        $fresh = spikeSend($a, 'A2.a.1', $a2a);

        expect($tree->depthOf(SpaceId::from(SPIKE_SPACE), $a1axy))->toBe(3)
            ->and(array_keys(spikeNodes()))->toHaveCount(3)
            ->and(spikeNodes()[$fresh]->path)->toBe(spikeSegment(2).spikeSegment(4).spikeSegment(8))
            ->and((string) spikeNodes()[$fresh]->root_id)->toBe($a2)
            ->and((int) spikeNodes()[$a2]->reply_count)->toBe(1);

        // (3) The rebuilder of the threads package builds the nodes of the old messages: chatom:repair --scan lists them,
        // --apply with the digest of a page writes them.
        $repair = spikeRepair();

        expect($repair['ids'])->toHaveCount(count($old) + 1)
            ->and($repair['pages'])->toBe(3)
            ->and($repair['drifted'])->toBeGreaterThan(0)
            ->and($repair['applied'])->toBeGreaterThan(0)
            ->and(spikeNodes())->toHaveCount(count($old) + 1)
            ->and(spikeRepair()['drifted'])->toBe(0);

        // The tree comes back in tree order, not creation order, on every page size.
        $order = [$a1, $a1a, $a1ax, $a1axy, $a1b];
        $subtree = $tree->subtree(SpaceId::from(SPIKE_SPACE), $a1, null, 50);

        expect(spikeIds($subtree))->toBe($order)
            ->and(array_map(static fn (ThreadNode $node): int => $node->depth, $subtree))->toBe([0, 1, 2, 3, 1])
            ->and(array_map(static fn (ThreadNode $node): int => $node->replyCount, $subtree))->toBe([2, 1, 1, 0, 0])
            ->and(spikePaged($a1, 2))->toBe($order)
            ->and(spikePaged($a1, 1))->toBe($order)
            ->and(spikeIds($tree->subtree(SpaceId::from(SPIKE_SPACE), $a1, $subtree[1]->path, 2)))->toBe([$a1ax, $a1axy])
            ->and(spikeIds($tree->roots(SpaceId::from(SPIKE_SPACE), $a, null, 10)))->toBe([$a1, $a2])
            ->and(spikeIds($tree->roots(SpaceId::from(SPIKE_SPACE), $a, null, 1)))->toBe([$a1])
            ->and($subtree[3]->path)->toBe(spikeSegment(1).spikeSegment(3).spikeSegment(6).spikeSegment(7))
            ->and($subtree[3]->parentId)->toBe($a1ax)
            ->and($subtree[3]->body)->toBe('A1.a.x.y');

        // (4) New topics are bound as subjects, and the nodes of new replies are written in the transaction of the send.
        $c = spikeTopic('Topic C', 'post:3');
        $subject = DB::table(spikeTable('acme_thread_subjects'))->where('channel_id', $c)->first();

        expect($subject)->not->toBeNull()
            ->and([$subject->subject_type, $subject->subject_id])->toBe(['board_topic', 'post:3'])
            ->and(DB::table(spikeTable('acme_board_topic_threads'))->where('channel_id', $c)->count())->toBe(1)
            ->and(DB::table(spikeTable('acme_thread_subjects'))->count())->toBe(1);

        // The stages follow the channel types the host lists: a message of the board's type gets a node, one of a type that
        // is not listed gets none, though the capability is on in the same space.
        $other = app(Channels::class)->create(new CreateChannel(type: 'team', createdBy: spikeActor(), space: SpaceId::from(SPIKE_SPACE), name: 'Team'));
        $c1 = spikeSend($c, 'C1');
        $unlisted = spikeSend($other->id->value, 'not a thread');

        expect(spikeNodes())->toHaveKey($c1)
            ->and(spikeNodes())->not->toHaveKey($unlisted)
            ->and((int) spikeNodes()[$c1]->depth)->toBe(0)
            ->and(spikeNodes()[$c1]->path)->toBe(spikeSegment(1));

        $nodesBefore = count(spikeNodes());
        $a1b1 = spikeSend($a, 'A1.b.1', $a1b);

        expect(spikeNodes())->toHaveCount($nodesBefore + 1)
            ->and(spikeNodes()[$a1b1]->path)->toBe(spikeSegment(1).spikeSegment(5).spikeSegment(9))
            ->and((int) spikeNodes()[$a1b]->reply_count)->toBe(1)
            ->and((int) spikeNodes()[$a1]->reply_count)->toBe(2);

        // A send that fails in Record rolls its node back with the message.
        PipelineTesting::stage(app(), StageDefinition::make('spike.fail-record')->for('message.send')->in(Phase::Record)->effects(Effects::Db)->handledBy(SpikeFailingRecord::class));
        $messages = DB::table(spikeTable('messages'))->count();
        $nodes = spikeNodes();

        expect(fn () => spikeSend($a, 'boom', $a1b1))->toThrow(RuntimeException::class, 'Record failed.')
            ->and(DB::table(spikeTable('messages'))->count())->toBe($messages)
            ->and(spikeNodes())->toEqual($nodes)
            ->and((int) spikeNodes()[$a1b1]->reply_count)->toBe(0);

        // A replayed send (same client key) answers from its receipt and writes no second node.
        $first = spikeSend($a, 'once', $a1b1, 'spike-key');
        $count = count(spikeNodes());
        $again = spikeSend($a, 'once', $a1b1, 'spike-key');

        expect($again)->toBe($first)
            ->and(spikeNodes())->toHaveCount($count)
            ->and((int) spikeNodes()[$a1b1]->reply_count)->toBe(1);

        // Depth: a reply may sit eight levels below its top-level message, and the ninth is a 422 raised before any write.
        $parent = $first;

        for ($level = 4; $level <= ThreadNodes::MAX_DEPTH; $level++) {
            $parent = spikeSend($a, "level {$level}", $parent);
        }
        expect((int) spikeNodes()[$parent]->depth)->toBe(ThreadNodes::MAX_DEPTH)
            ->and(strlen(spikeNodes()[$parent]->path))->toBe(180);

        $messages = DB::table(spikeTable('messages'))->count();

        try {
            spikeSend($a, 'level 9', $parent);
            $rejected = null;
        } catch (MessageRejectedException $exception) {
            $rejected = $exception;
        }

        expect($rejected)->toBeInstanceOf(MessageRejectedException::class)
            ->and($rejected->reason()->code())->toBe('acme.threads.depth_exceeded')
            ->and(ErrorStatus::http($rejected->category()))->toBe(422)
            ->and($rejected->category())->toBe(ErrorCategory::Invalid)
            ->and(DB::table(spikeTable('messages'))->count())->toBe($messages);

        // (5) A hidden or deleted reply stays in the tree as a tombstone, and positions beyond 10^10 still sort as the tree.
        DB::table(spikeTable('messages'))->where('id', $a1a)->update(['status' => 'hidden']);
        DB::table(spikeTable('messages'))->where('id', $a1b)->update(['deleted_at' => now()]);
        $subtree = $tree->subtree(SpaceId::from(SPIKE_SPACE), $a1, null, 50);
        $byId = array_column(array_map(static fn (ThreadNode $node): array => ['id' => $node->messageId, 'node' => $node], $subtree), 'node', 'id');

        expect($byId[$a1a]->tombstone)->toBeTrue()
            ->and($byId[$a1a]->body)->toBeNull()
            ->and($byId[$a1b]->tombstone)->toBeTrue()
            ->and($byId[$a1b]->body)->toBeNull()
            ->and($byId[$a1b]->replyCount)->toBe(1)
            ->and($byId[$a1ax]->tombstone)->toBeFalse()
            ->and($byId[$a1ax]->body)->toBe('A1.a.x')
            ->and(spikeIds($subtree)[0])->toBe($a1)
            ->and(array_search($a1b1, spikeIds($subtree), true))->toBeGreaterThan(array_search($a1b, spikeIds($subtree), true));

        DB::table(spikeTable('channels'))->where('id', $a)->update(['next_message_position' => 10_000_000_000]);
        $late = spikeSend($a, 'late root');
        $lateReply = spikeSend($a, 'late reply to A1', $a1);
        $latePosition = (int) DB::table(spikeTable('messages'))->where('id', $lateReply)->value('position');
        $roots = spikeIds($tree->roots(SpaceId::from(SPIKE_SPACE), $a, null, 10));
        $subtree = $tree->subtree(SpaceId::from(SPIKE_SPACE), $a1, null, 50);

        expect($latePosition)->toBeGreaterThan(10_000_000_000)
            ->and($roots)->toBe([$a1, $a2, $late])
            ->and(spikeIds($subtree)[array_key_last($subtree)])->toBe($lateReply)
            ->and(spikeNodes()[$lateReply]->path)->toBe(spikeSegment(1).spikeSegment($latePosition))
            ->and(strlen(spikeNodes()[$lateReply]->path))->toBe(40)
            ->and(spikeNodes()[$lateReply]->path)->toMatch('/^[0-9]+$/')
            ->and(spikePaged($a1, 3))->toBe(spikeIds($subtree));

        // (6) The registry knows the integration component depends on the threads component: uninstalling the latter is refused.
        $tables = Schema::getTableListing(schemaQualified: false);
        $exit = Artisan::call('chatom:schema:uninstall', ['--space' => SPIKE_SPACE, '--component' => 'acme_threads', '--force' => true]);
        $output = Artisan::output();

        expect($exit)->not->toBe(0)
            ->and($output)->toContain('SCHEMA_UNINSTALL_DEPENDENT')
            ->toContain('acme_board_threads')
            ->and(Schema::getTableListing(schemaQualified: false))->toBe($tables)
            ->and(spikeNodes())->not->toBeEmpty();
    })->with(['bigint', 'ulid', 'uuid7']);
});
