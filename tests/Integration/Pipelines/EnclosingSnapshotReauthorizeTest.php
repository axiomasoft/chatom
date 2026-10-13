<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Contracts\Operations;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Plugins\SeatOps\SeatOpsPlugin;
use Chatom\Tests\Fixtures\Plugins\SeatOps\SeatPostCommand;
use Chatom\Tests\Fixtures\Plugins\SeatOps\WithSeatOpsPlugin;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Core operations inside a transaction the host opened (D20): the host's first plain read fixes the transaction's
 * snapshot under MySQL REPEATABLE READ, and a revoke another session commits after it is invisible to plain reads of
 * that transaction. Reauthorize and a receipt replay decide on the seat read with a lock — as committed now — so the
 * revoked sender is refused and nothing is written. On PostgreSQL (READ COMMITTED) the same scenario must hold too.
 * Two sessions on PostgreSQL or MySQL; SQLite has a single writer and skips.
 */
uses(WithSeatOpsPlugin::class);

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)) {
        $this->markTestSkipped('An enclosing snapshot needs two independent sessions on PostgreSQL or MySQL; SQLite has a single writer.');
    }

    if (! Schema::hasTable('chatom_channels')) {
        expect(Artisan::call('migrate', ['--force' => true]))->toBe(0);
    }

    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    snapshotClean();
    config()->set('database.connections.snapshot_competitor', config('database.connections.'.DB::getDefaultConnection()));
});

afterEach(function (): void {
    if (in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)) {
        while (DB::connection()->transactionLevel() > 0) {
            DB::connection()->rollBack();
        }

        DB::purge('snapshot_competitor');
        snapshotClean();
    }
});

/** The committed fixtures of this file: no RefreshDatabase transaction, so the second session sees them. */
function snapshotClean(): void
{
    $db = DB::connection();
    // MySQL lists every database the user can see: with one database per parallel worker that includes the other workers' tables.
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

function snapshotCompetitor(): Connection
{
    return DB::connection('snapshot_competitor');
}

function snapshotActor(string $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Snapshot '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function snapshotSender(): Actor
{
    return snapshotActor('7d1e2f30-4a5b-7c6d-8e9f-a0b1c2d3e4f5');
}

/** A messaging channel where the sender holds a member seat, committed. */
function snapshotChannel(): Channel
{
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => snapshotSender()->getChatomId()]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => snapshotSender()->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

function snapshotSend(Channel $channel, string $body, ?string $clientKey = null): Message
{
    return app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(), sender: snapshotSender(), body: $body, clientMessageId: $clientKey,
    ));
}

/** The moderator's revoke on the other session, as member.remove takes it: the channel row first, then the seat. */
function snapshotRevoke(Channel $channel): void
{
    snapshotCompetitor()->transaction(static function () use ($channel): void {
        snapshotCompetitor()->table($channel->getTable())->where('id', $channel->getKey())->lockForUpdate()->first();
        snapshotCompetitor()->table('chatom_members')
            ->where('channel_id', $channel->getKey())->where('actor_id', snapshotSender()->getChatomId())
            ->update(['left_at' => now()]);
    });
}

/**
 * Run $work inside a host transaction whose snapshot was fixed by a plain read of the seat before $change committed
 * on the other session; the host transaction is rolled back afterwards.
 */
function snapshotInHostTransaction(Channel $channel, Closure $change, Closure $work): void
{
    $db = DB::connection();
    $db->beginTransaction();

    try {
        // The host's first plain read: under MySQL REPEATABLE READ it fixes the snapshot here.
        expect($db->table('chatom_members')->where('channel_id', $channel->getKey())->whereNull('left_at')->count())->toBe(1);
        $change($channel);
        $work();
    } finally {
        $db->rollBack();
    }
}

it('refuses a send of a sender revoked after the host transaction read the seat, writing nothing', function (): void {
    $channel = snapshotChannel();

    snapshotInHostTransaction($channel, snapshotRevoke(...), function () use ($channel): void {
        expect(fn () => snapshotSend($channel, 'after the revoke'))->toThrow(NotAMemberException::class)
            ->and(Message::query()->count())->toBe(0);
    });
});

it('refuses the replay of a send key to a sender revoked after the host transaction read the seat', function (): void {
    $channel = snapshotChannel();
    $sent = snapshotSend($channel, 'protected body', 'snapshot-key');

    snapshotInHostTransaction($channel, snapshotRevoke(...), function () use ($channel, $sent): void {
        expect(fn () => snapshotSend($channel, 'protected body', 'snapshot-key'))->toThrow(NotAMemberException::class)
            ->and(Message::query()->whereKey($sent->getKey())->value('body'))->toBe('protected body');
    });
});

it('refuses an edit of an author revoked after the host transaction read the seat', function (): void {
    $channel = snapshotChannel();
    $sent = snapshotSend($channel, 'original');

    snapshotInHostTransaction($channel, snapshotRevoke(...), function () use ($sent): void {
        expect(fn () => app(MessageService::class)->edit($sent, EditMessageInput::forMessage($sent, body: 'edited'), snapshotSender()))
            ->toThrow(ActionNotAllowedException::class)
            ->and(Message::query()->whereKey($sent->getKey())->value('body'))->toBe('original');
    });
});

it('refuses a send of a sender muted after the host transaction read the seat', function (): void {
    $channel = snapshotChannel();
    $mute = static fn (Channel $channel) => snapshotCompetitor()->table('chatom_members')
        ->where('channel_id', $channel->getKey())->where('actor_id', snapshotSender()->getChatomId())
        ->update(['muted_until' => now()->addHour()]);

    snapshotInHostTransaction($channel, $mute, function () use ($channel): void {
        expect(fn () => snapshotSend($channel, 'while muted'))->toThrow(MessageRejectedException::class, 'muted')
            ->and(Message::query()->count())->toBe(0);
    });
});

it('refuses a contributed operation of an actor revoked after the host transaction read the seat', function (): void {
    $channel = snapshotChannel();
    $post = static fn () => app(Operations::class)->run(
        SeatOpsPlugin::OPERATION, SpaceId::from('default'), ActorRef::of('user', snapshotSender()->getChatomId()), new SeatPostCommand(ChannelId::from((string) $channel->getKey())),
    );

    snapshotInHostTransaction($channel, snapshotRevoke(...), function () use ($post): void {
        // Authorize ran on the host's snapshot and admitted the actor; the plugin's Reauthorize asks the Authorizer in the
        // runner's decision frame, which reads the seat as committed now.
        expect($post)->toThrow(RuntimeException::class, 'Not allowed to post.');
    });
});
