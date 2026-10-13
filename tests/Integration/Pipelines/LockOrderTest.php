<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Contracts\Operations;
use Chatom\ReadState\Internal\Services\ReadReceiptService;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Plugins\SeatOps\SeatOpsPlugin;
use Chatom\Tests\Fixtures\Plugins\SeatOps\SeatPostCommand;
use Chatom\Tests\Fixtures\Plugins\SeatOps\WithSeatOpsPlugin;
use Chatom\Tests\Support\Security\MatrixFixture;
use Chatom\Tests\Support\Security\MatrixRows;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(WithSeatOpsPlugin::class);

/**
 * Every operation takes the channel row first (read.mark shared, the others exclusive), so operations on one channel
 * meet at it and never wait on each other's seat or message rows in opposite orders. A read.mark that took the seat
 * and then the target message deadlocked with an edit of that message by the same member, which holds the message and
 * then asks for the seat (Reauthorize reads it with a lock, D20). The statements that lock are read from the driver, so
 * the test needs PostgreSQL or MySQL (SQLite has no row locks).
 */
beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)) {
        $this->markTestSkipped('Row locks are visible on PostgreSQL and MySQL only.');
    }

    if (! Schema::hasTable('chatom_channels')) {
        expect(Artisan::call('migrate', ['--force' => true]))->toBe(0);
    }

    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    lockOrderClean();
});

afterEach(function (): void {
    if (in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)) {
        lockOrderClean();
    }
});

/** The committed fixtures of this file: no RefreshDatabase transaction. */
function lockOrderClean(): void
{
    $db = DB::connection();
    $schema = $db->getDriverName() === 'mysql' ? $db->getDatabaseName() : null;
    $tables = array_values(array_diff($db->getSchemaBuilder()->getTableListing($schema, schemaQualified: false), ['migrations']));

    if ($tables === []) {
        return;
    }

    if ($db->getDriverName() === 'pgsql') {
        $db->statement('TRUNCATE TABLE '.implode(', ', array_map(static fn (string $table): string => '"'.$table.'"', $tables)).' CASCADE');

        return;
    }

    $db->getSchemaBuilder()->withoutForeignKeyConstraints(static function () use ($db, $tables): void {
        foreach ($tables as $table) {
            $db->table($table)->delete();
        }
    });
}

function lockOrderActor(): Actor
{
    return new class implements Actor
    {
        public function getChatomId(): string
        {
            return '7d1e2f30-4a5b-7c6d-8e9f-a0b1c2d3e4f5';
        }

        public function getChatomName(): string
        {
            return 'Lock order';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/** @return array{0: Channel, 1: Message} */
function lockOrderFixture(): array
{
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => lockOrderActor()->getChatomId()]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => lockOrderActor()->getChatomId(),
        'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
    ]);

    return [$channel, app(MessageService::class)->send(new SendMessageInput(channelId: (string) $channel->getKey(), sender: lockOrderActor(), body: 'first'))];
}

/** @return array{tables: list<string>, modes: array<string, string>} the tables whose rows $work locks, in the order it locks them, and the strongest mode taken on each (update|share) */
function lockOrderLocks(Closure $work): array
{
    $tables = [];
    $modes = [];
    DB::listen(static function (QueryExecuted $query) use (&$tables, &$modes): void {
        if (preg_match('/\b(for update|for share|lock in share mode)\b/i', $query->sql, $lock) === 1 && preg_match('/\bfrom ["`]?(chatom_[a-z_]+)/i', $query->sql, $match) === 1) {
            $tables[] = $match[1];
            $modes[$match[1]] = ($modes[$match[1]] ?? null) === 'update' || strtolower($lock[1]) === 'for update' ? 'update' : 'share';
        }
    });
    $work();

    return ['tables' => $tables, 'modes' => $modes];
}

/** @return list<string> the tables whose rows $work locks, in the order it locks them */
function lockOrderOf(Closure $work): array
{
    return lockOrderLocks($work)['tables'];
}

it('locks the channel before any seat or message in every operation', function (): void {
    [$channel, $message] = lockOrderFixture();
    $actor = lockOrderActor();

    $orders = [
        'send' => lockOrderOf(fn () => app(MessageService::class)->send(new SendMessageInput(channelId: (string) $channel->getKey(), sender: $actor, body: 'second'))),
        'edit' => lockOrderOf(fn () => app(MessageService::class)->edit($message, EditMessageInput::forMessage($message, body: 'edited'), $actor)),
        'read.mark' => lockOrderOf(fn () => app(ReadReceiptService::class)->markRead($channel, $actor, $message)),
    ];

    foreach ($orders as $operation => $tables) {
        expect($tables)->not->toBe([], $operation)
            ->and($tables[0])->toBe('chatom_channels', $operation.' locks '.implode(' → ', $tables));
    }
});

/**
 * The locks one compiled operation takes when an allowed actor runs it, in order: the scenario of its authorization
 * matrix row (every compiled operation has one), or the plugin fixture `seat-ops.post`.
 *
 * @return array{tables: list<string>, modes: array<string, string>, channel: string, seats: string}
 */
function lockOrderRun(string $operation): array
{
    if ($operation === SeatOpsPlugin::OPERATION) {
        [$channel] = lockOrderFixture();
        $locks = lockOrderLocks(static fn () => app(Operations::class)->run(
            $operation, SpaceId::from('default'), ActorRef::of('user', lockOrderActor()->getChatomId()), new SeatPostCommand(ChannelId::from((string) $channel->getKey())),
        ));

        return [...$locks, 'channel' => 'chatom_channels', 'seats' => 'chatom_members'];
    }

    $row = array_find(MatrixRows::all(), static fn (array $row): bool => $row['op'] === $operation && ! isset($row['scenario']))
        ?? throw new LogicException("No authorization matrix row runs [{$operation}].");
    $role = array_find(['owner', 'moderator', 'member'], static fn (string $role): bool => ($row['expect'][$role] ?? null) === 'allow')
        ?? throw new LogicException("No role may run [{$operation}].");
    $fixture = new MatrixFixture($row, $role);
    $definition = app(SpaceDefinitions::class)->get(SpaceId::from($row['space']));
    $table = static fn (string $model): string => (new ($definition->model($model)))->getTable();

    return [...lockOrderLocks(static fn () => $fixture->php()), 'channel' => $table('channel'), 'seats' => $table('member')];
}

/**
 * I1 of the stage/operation SPI (D25, D26): rows shared by many channels (forum categories and tags) first, then the
 * channel row, which every operation takes before any seat or target row and so serialises on: an operation that holds
 * the channel exclusively cannot meet another on a seat and a target row in opposite orders. The one exception is
 * `read.mark`, which takes the channel shared so readers run side by side; it is the only operation that may, and it
 * takes seat then message like every other reader. A new shared-channel operation fails here until it is ordered
 * against the others. Receipts and the outbox are bookkeeping of the write and follow the decision.
 */
it('locks the channel row before any seat or target row in every registered operation', function (): void {
    $operations = array_keys(app(RuntimeDefinitions::class)->pipelines->pipelines);
    $taxonomy = [(new ForumCategory)->getTable(), (new ForumTag)->getTable()];
    $violations = [];
    $shared = [];

    expect($operations)->toContain('message.send', 'read.mark', 'forum.cast-vote', SeatOpsPlugin::OPERATION);

    foreach ($operations as $operation) {
        lockOrderClean();
        ['tables' => $tables, 'channel' => $channel, 'seats' => $seats, 'modes' => $modes] = lockOrderRun($operation);
        $decisive = array_values(array_filter($tables, static fn (string $table): bool => preg_match('/_(?:receipts|outbox)$/', $table) !== 1));
        $afterTaxonomy = array_values(array_filter($decisive, static fn (string $table): bool => ! in_array($table, $taxonomy, true)));

        if ((in_array($seats, $decisive, true) || in_array($channel, $decisive, true)) && ($afterTaxonomy[0] ?? null) !== $channel) {
            $violations[] = $operation.': locks '.implode(' → ', $tables).' (the channel row is not first)';
        }

        // D25: rows shared by many channels come before any channel row.
        $firstChannel = array_search($channel, $decisive, true);

        if ($firstChannel !== false && array_intersect(array_slice($decisive, (int) $firstChannel), $taxonomy) !== []) {
            $violations[] = $operation.': locks '.implode(' → ', $tables).' (taxonomy after the channel row)';
        }

        if (($modes[$channel] ?? null) === 'share') {
            $shared[] = $operation;
        }
    }

    expect($violations)->toBe([])->and($shared)->toBe(['read.mark']);
});

it('locks forum category and tag rows before the channel row when a topic is created with them', function (): void {
    $row = array_find(MatrixRows::all(), static fn (array $row): bool => $row['op'] === 'forum.create-topic' && ! isset($row['scenario'])) ?? throw new LogicException('No matrix row runs forum.create-topic.');
    $fixture = new MatrixFixture($row, 'owner');
    ForumCategory::query()->create(['slug' => 'lock-order', 'title' => 'Lock order', 'position' => 1]);
    ForumTag::query()->create(['slug' => 'lock-order-tag', 'title' => 'Lock order tag']);
    [$category, $tag, $channels] = [(new ForumCategory)->getTable(), (new ForumTag)->getTable(), (new ForumChannel)->getTable()];

    $tables = lockOrderOf(static fn () => app(Operations::class)->run(
        'forum.create-topic', $fixture->space, $fixture->ref, new CreateTopicCommand('Ordered', $fixture->actor, 'Body', categorySlug: 'lock-order', tagSlugs: ['lock-order-tag']),
    ));

    expect($tables)->toContain($category, $tag, $channels)
        ->and(array_search($category, $tables, true))->toBeLessThan((int) array_search($channels, $tables, true))
        ->and(array_search($tag, $tables, true))->toBeLessThan((int) array_search($channels, $tables, true));
});

it('lets a member mark a message read while an edit of it holds the message and asks for the seat', function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Two concurrent sessions need pcntl.');
    }

    [$channel, $message] = lockOrderFixture();
    $actor = lockOrderActor();
    $driver = DB::connection()->getDriverName();
    $result = sys_get_temp_dir().'/chatom-lock-order-'.bin2hex(random_bytes(4)).'.json';
    config()->set('database.connections.lock_order_edit', config('database.connections.'.DB::getDefaultConnection()));
    $forked = false;
    $pid = 0;

    // The edit's locks as it takes them (LockMessage, then the Reauthorize seat read), on a session of its own: it starts
    // the moment the reader holds its seat, so a reader that went on to ask for the message would wait for the edit,
    // which waits for the seat, and the server would end one of them as the deadlock victim.
    DB::listen(static function (QueryExecuted $query) use (&$forked, &$pid, $channel, $message, $actor, $driver, $result): void {
        if ($forked || preg_match('/from ["`]?chatom_members["`]? where .*for update/i', $query->sql) !== 1) {
            return;
        }

        $forked = true;
        $pid = pcntl_fork();

        if ($pid === 0) {
            $outcome = ['status' => 'ok'];

            try {
                $edit = DB::connection('lock_order_edit');
                $driver === 'pgsql' ? $edit->statement("set lock_timeout = '15s'") : $edit->statement('set session innodb_lock_wait_timeout = 15');
                $edit->transaction(static function () use ($edit, $channel, $message, $actor): void {
                    $edit->table('chatom_channels')->where('id', $channel->getKey())->lockForUpdate()->first();
                    $edit->table('chatom_messages')->where('id', $message->getKey())->lockForUpdate()->first();
                    $edit->table('chatom_members')->where('channel_id', $channel->getKey())->where('actor_id', $actor->getChatomId())->lockForUpdate()->first();
                });
            } catch (Throwable $e) {
                $outcome = ['status' => 'failed', 'message' => substr($e->getMessage(), 0, 200)];
            }

            file_put_contents($result, json_encode($outcome));
            posix_kill(getmypid(), SIGKILL);
        }

        sleep(2); // the edit session is now holding what it holds and waiting for what the reader holds
    });

    try {
        app(ReadReceiptService::class)->markRead($channel, $actor, $message);
    } finally {
        if ($pid > 0) {
            pcntl_waitpid($pid, $status);
        }
        $outcome = is_file($result) ? json_decode((string) file_get_contents($result), true) : ['status' => 'not run'];
        @unlink($result);
        DB::purge('lock_order_edit');
    }

    expect($forked)->toBeTrue()
        ->and(ChannelMember::query()->where('channel_id', $channel->getKey())->value('last_read_message_id'))->toBe((string) $message->getKey())
        ->and($outcome)->toBe(['status' => 'ok']);
});
