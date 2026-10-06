<?php

declare(strict_types=1);

use Chatom\Bench\Dataset\Generator;
use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\Names;
use Chatom\Bench\Dataset\SeedManifest;
use Chatom\Bench\Dataset\Tier;
use Chatom\Bench\Http\BenchSpaceBProvider;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // Compile the second space, create its tables and journal the steps like `migrate` would, so `chatom:doctor`
    // sees tables the journal owns (the stand reaches the same state through `chatom:schema:sync` + `migrate`).
    ChatomConfig::override(['chatom.spaces' => [BenchSpaceBProvider::class]]);
    app()->forgetInstance(CompiledSchema::class);
    (new SchemaFixtures)->migrate(app(RuntimeDefinitions::class)->spaces->get(Names::SPACE_B));

    foreach (app(CompiledSchema::class)->plan(Names::SPACE_B) as $step) {
        DB::table('migrations')->insert(['migration' => $step->migration, 'batch' => 1_000]);
    }
});

function benchSeed(): Generator
{
    return new Generator(Tier::mini(), app(SpaceDefinitions::class), app(SpaceTransactions::class), app(StringEncrypter::class));
}

function benchSpace(string $id): Space
{
    return app(SpaceDefinitions::class)->get(SpaceId::from($id));
}

function benchConnection(string $id): Connection
{
    return app(SpaceTransactions::class)->connection(SpaceId::from($id));
}

/** Direct-query proof of the invariants `chatom:doctor` and the send path rely on. @return list<string> */
function benchInvariantViolations(string $spaceId, ?string $stormMessageId): array
{
    $space = benchSpace($spaceId);
    $db = benchConnection($spaceId);
    $violations = [];
    $seats = $db->table($space->table('members'))->whereNull('left_at')->groupBy('channel_id')->selectRaw('channel_id, count(*) as aggregate')->pluck('aggregate', 'channel_id');
    $positions = $db->table($space->table('messages'))->groupBy('channel_id')->selectRaw('channel_id, max(position) as high, count(*) as total, min(position) as low')->get()->keyBy('channel_id');

    foreach ($db->table($space->table('channels'))->get() as $channel) {
        $stats = $positions[$channel->id] ?? null;
        $high = (int) ($stats->high ?? 0);

        if ($high !== (int) ($stats->total ?? 0) || (int) ($stats->low ?? 1) !== 1) {
            $violations[] = "{$channel->id}: positions are not 1..N";
        }

        if ($high !== (int) $channel->next_message_position) {
            $violations[] = "{$channel->id}: next_message_position {$channel->next_message_position} != {$high}";
        }

        if ((int) ($seats[$channel->id] ?? 0) !== (int) $channel->member_count) {
            $violations[] = "{$channel->id}: member_count {$channel->member_count} != active seats";
        }

        $last = $db->table($space->table('messages'))->where('channel_id', $channel->id)->orderByDesc('position')->first();

        if (($last->id ?? null) !== $channel->last_message_id) {
            $violations[] = "{$channel->id}: last_message_id is not the highest position";
        }
    }

    if ($stormMessageId !== null) {
        $grouped = $db->table($space->table('reactions'))->where('message_id', $stormMessageId)->groupBy('emoji')->selectRaw('emoji, count(*) as aggregate')->pluck('aggregate', 'emoji')->map(fn ($n): int => (int) $n)->all();
        $summary = json_decode((string) $db->table($space->table('messages'))->where('id', $stormMessageId)->value('reaction_summary'), true);
        ksort($grouped);
        ksort($summary);

        if ($grouped !== $summary) {
            $violations[] = 'reaction_summary does not match the grouped reactions';
        }
    }

    return $violations;
}

function benchDoctor(string $space): array
{
    $exit = Artisan::call('chatom:doctor', ['--format' => 'json', '--space' => $space]);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    return ['exit' => $exit] + $report;
}

it('seeds the mini tier with the documented cardinalities', function (): void {
    $manifest = benchSeed()->run();
    $a = $manifest->counts[Names::SPACE_A];
    $b = $manifest->counts[Names::SPACE_B];
    $tier = Tier::mini();

    expect($a['channels'])->toBe($tier->channels)
        ->and($a['messages'])->toBe(3000)
        ->and($a['reactions'])->toBe(500)
        ->and($a['poll_extensions'])->toBe(1)
        ->and($a['poll_votes'])->toBe(100)
        ->and($a['webhook_endpoints'])->toBe(3)
        ->and($a['attachments'])->toBe(10)
        ->and($b['channels'])->toBe(5)
        ->and($b['messages'])->toBe(500)
        ->and(benchConnection(Names::SPACE_A)->table(benchSpace(Names::SPACE_A)->table('messages'))->count())->toBe(3000)
        ->and(benchConnection(Names::SPACE_A)->table(benchSpace(Names::SPACE_A)->table('members'))->count())->toBe($a['members'])
        ->and(benchConnection(Names::SPACE_A)->table(benchSpace(Names::SPACE_A)->table('channels'))->where('id', (new Layout($tier))->channelId(Names::HOT_CHANNEL))->value('next_message_position'))->toBe(2000);
});

it('keeps the generator invariants in both spaces', function (): void {
    benchSeed()->run();
    $layout = new Layout(Tier::mini());

    expect(benchInvariantViolations(Names::SPACE_A, $layout->stormMessageId()))->toBe([])
        ->and(benchInvariantViolations(Names::SPACE_B, null))->toBe([]);
});

it('seeds readers with the documented backlogs', function (): void {
    benchSeed()->run();
    $tier = Tier::mini();
    $layout = new Layout($tier);
    $members = benchConnection(Names::SPACE_A)->table(benchSpace(Names::SPACE_A)->table('members'));

    foreach (Names::READERS as $reader => $name) {
        $read = (int) (clone $members)->where('channel_id', $layout->channelId(Names::HOT_CHANNEL))->where('user_id', $layout->readerId($reader))->value('last_read_position');

        expect($tier->hotMessages - $read)->toBe($tier->readerBacklogs[$reader], $name);
    }
});

it('passes chatom:doctor in both spaces', function (): void {
    benchSeed()->run();

    foreach ([Names::SPACE_A, Names::SPACE_B] as $space) {
        $report = benchDoctor($space);
        $errors = array_filter($report['findings'], fn (array $finding): bool => $finding['severity'] === 'error');
        $drift = array_filter($report['findings'], fn (array $finding): bool => str_starts_with($finding['code'], 'DOC-DRIFT'));

        expect($report['exit'])->toBe(0, $space)
            ->and($report['ok'])->toBeTrue($space)
            ->and($errors)->toBe([])
            ->and($drift)->toBe([]);
    }
});

it('produces the same manifest on every run and the ids it digests are the ones in the tables', function (): void {
    $first = benchSeed()->run();

    foreach ([Names::SPACE_A, Names::SPACE_B] as $spaceId) {
        $space = benchSpace($spaceId);
        $db = benchConnection($spaceId);

        foreach (['reactions', 'poll_votes', 'poll_extensions', 'attachments', 'webhook_endpoints', 'messages', 'members', 'channels'] as $entity) {
            if ($db->getSchemaBuilder()->hasTable($space->table($entity))) {
                $db->table($space->table($entity))->delete();
            }
        }
    }

    $second = benchSeed()->run();

    expect($second->sha256())->toBe($first->sha256())
        ->and($second->counts)->toBe($first->counts);

    foreach (['channels', 'members', 'messages', 'reactions'] as $entity) {
        $stored = benchConnection(Names::SPACE_A)->table(benchSpace(Names::SPACE_A)->table($entity))->orderBy('id')->limit(SeedManifest::SAMPLE)->pluck('id')->all();

        expect(SeedManifest::digestOf($stored))->toBe($second->idDigests[Names::SPACE_A][$entity], $entity);
    }
});

it('changes the manifest when the seed changes', function (): void {
    $manifest = benchSeed()->run();
    $other = (new SeedManifest($manifest->tier, 1, $manifest->counts, $manifest->idDigests))->sha256();

    expect($other)->not->toBe($manifest->sha256());
});

it('detects a corrupted position counter (negative control)', function (): void {
    benchSeed()->run();
    $layout = new Layout(Tier::mini());
    $space = benchSpace(Names::SPACE_A);

    benchConnection(Names::SPACE_A)->table($space->table('channels'))
        ->where('id', $layout->channelId(Names::HOT_CHANNEL))
        ->increment('next_message_position');

    $violations = benchInvariantViolations(Names::SPACE_A, $layout->stormMessageId());

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toContain('next_message_position');
});

it('detects a drifted member_count through chatom:doctor (negative control)', function (): void {
    benchSeed()->run();
    $layout = new Layout(Tier::mini());

    benchConnection(Names::SPACE_A)->table(benchSpace(Names::SPACE_A)->table('channels'))
        ->where('id', $layout->channelId(Names::ROSTER_CHANNEL))
        ->increment('member_count');

    $codes = array_column(benchDoctor(Names::SPACE_A)['findings'], 'code');

    expect($codes)->toContain('DOC-DRIFT-001');
});

it('refuses a space that does not use uuid7 ids', function (): void {
    ChatomConfig::override(['chatom.ids.default' => 'ulid']);

    expect(fn () => benchSeed()->run())->toThrow(LogicException::class, 'bench datasets require uuid7');
});
