<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Actors\Internal\Services\ActorRegistry;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\FindChannel;
use Chatom\Chatom;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Data\AddMember;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\SendMessage;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Services\QueryProbe;
use Chatom\Testkit\Internal\Services\QueryTrace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/*
 * Statement budgets of the write and read hot paths through the application API. The property under test is
 * that the count is fixed per operation (or per seat for a roster), never a function of the channel's size;
 * the ceilings are the measured counts, so a new query on these paths must update them deliberately.
 */

uses(RefreshDatabase::class);

final class HotPathBudgetActors implements ActorProvider
{
    public function type(): string
    {
        return 'user';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function resolveMany(array $ids): array
    {
        return array_combine($ids, array_map(static fn (string $id): TestActor => new TestActor($id), $ids));
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof TestActor;
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    app()->instance(ActorDirectory::class, new ActorRegistry([new HotPathBudgetActors]));
});

function budgetUser(int $n): ActorRef
{
    return ActorRef::of('user', sprintf('bb%06d-0000-4000-8000-%012d', $n, $n));
}

/** A channel owned by user 0 seating users 1..$members. */
function budgetChannel(int $members, string $name): ChannelView
{
    return app(Chatom::class)->channels()->create(new CreateChannel(
        type: 'messaging',
        createdBy: budgetUser(0),
        members: array_map(budgetUser(...), range(1, $members)),
        name: $name,
    ));
}

function budgetSend(ChannelId $channel, int $sender, string $body): QueryTrace
{
    return QueryProbe::capture(fn () => app(Chatom::class)->messages()->send(SendMessage::text($channel, budgetUser($sender), $body)));
}

/** The captured SQL without identifier quotes, so one needle matches sqlite, pgsql and mysql. */
function budgetSql(QueryTrace $trace): string
{
    return str_replace(['"', '`'], '', $trace->sqlBlob());
}

it('creates a channel with a fixed cost per seated member', function (): void {
    $small = QueryProbe::capture(fn () => budgetChannel(2, 'small'))->count();
    $large = QueryProbe::capture(fn () => budgetChannel(12, 'large'))->count();

    // Per seat: its member.added outbox event (insert, consumer read, settle); initial seats bulk-insert in one query.
    expect(($large - $small) / 10)->toBe(3)
        ->and($small)->toBeLessThanOrEqual(15);
});

it('sends with a statement count independent of the roster size', function (): void {
    $small = budgetChannel(2, 'small');
    $large = budgetChannel(40, 'large');
    budgetSend($small->id, 1, 'warm');
    budgetSend($large->id, 1, 'warm');

    $smallTrace = budgetSend($small->id, 1, 'plain text');
    $largeTrace = budgetSend($large->id, 1, 'plain text');

    if ($path = getenv('CHATOM_BUDGET_OBSERVATIONS')) {
        file_put_contents($path, json_encode($largeTrace->queries, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    expect($largeTrace->count())->toBe($smallTrace->count())
        // 10: pre-transaction channel lookup is reused by AuthorizeSender (Phase::Authorize only).
        ->and($largeTrace->count())->toBeLessThanOrEqual(10)
        // The null push driver reads no roster; a plain message reads no extension child table and no attachments.
        ->and(budgetSql($largeTrace))->not->toContain('notifications = ?')
        ->and(budgetSql($largeTrace))->not->toContain('chatom_polls')
        ->and(budgetSql($largeTrace))->not->toContain('from chatom_attachments')
        ->and(budgetSql($largeTrace))->not->toContain('count(*)');
});

it('reads a history page of plain messages without extension child queries', function (): void {
    $channel = budgetChannel(2, 'history');

    foreach (range(1, 30) as $i) {
        budgetSend($channel->id, $i % 3, 'message '.$i);
    }

    $short = QueryProbe::capture(fn () => app(Chatom::class)->messages()->history(new MessageHistory(channel: $channel->id, limit: 5)));
    $long = QueryProbe::capture(fn () => app(Chatom::class)->messages()->history(new MessageHistory(channel: $channel->id, limit: 30)));

    expect($long->count())->toBe($short->count())
        ->and($long->count())->toBeLessThanOrEqual(3)
        ->and(budgetSql($long))->not->toContain('chatom_polls');
});

it('adds a member without recounting the roster', function (): void {
    $small = budgetChannel(2, 'small');
    $large = budgetChannel(40, 'large');
    $add = fn (ChannelView $channel, int $user): QueryTrace => QueryProbe::capture(fn () => app(Chatom::class)->members()->add(new AddMember(
        channel: $channel->id,
        member: budgetUser($user),
        actor: budgetUser(0),
    )));

    $smallTrace = $add($small, 500);
    $largeTrace = $add($large, 501);

    expect($largeTrace->count())->toBe($smallTrace->count())
        ->and(budgetSql($largeTrace))->not->toContain('count(*)')
        ->and(app(Chatom::class)->channels()->find(new FindChannel($large->id))->memberCount)->toBe(42);
});

/*
 * Baseline recorded at 3e7acbe0 (sqlite, query log): measured statement counts per hot path. A count above its
 * baseline fails; lowering a baseline after an optimisation is deliberate, raising one is forbidden.
 */
it('keeps every hot path within its recorded statement baseline', function (): void {
    $baseline = ['create_2_members' => 15, 'create_per_seat' => 3, 'send' => 10, 'history_page' => 3, 'add_member' => 15];

    $small = QueryProbe::capture(fn () => budgetChannel(2, 'baseline small'))->count();
    $large = QueryProbe::capture(fn () => budgetChannel(12, 'baseline large'))->count();
    $sendTo = budgetChannel(40, 'baseline send');
    budgetSend($sendTo->id, 1, 'warm');
    $history = budgetChannel(2, 'baseline history');

    foreach (range(1, 30) as $i) {
        budgetSend($history->id, $i % 3, 'message '.$i);
    }

    $measured = [
        'create_2_members' => $small,
        'create_per_seat' => (int) (($large - $small) / 10),
        'send' => budgetSend($sendTo->id, 1, 'plain text')->count(),
        'history_page' => QueryProbe::capture(fn () => app(Chatom::class)->messages()->history(new MessageHistory(channel: $history->id, limit: 30)))->count(),
        'add_member' => QueryProbe::capture(fn () => app(Chatom::class)->members()->add(new AddMember(
            channel: $sendTo->id,
            member: budgetUser(501),
            actor: budgetUser(0),
        )))->count(),
    ];

    foreach ($baseline as $path => $ceiling) {
        expect($measured[$path])->toBeLessThanOrEqual($ceiling, "{$path} exceeds its baseline of {$ceiling} statements");
    }
});
