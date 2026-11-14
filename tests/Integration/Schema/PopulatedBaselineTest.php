<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Tests\Fixtures\Schema\Populated\PopulatedBaseline;
use Chatom\Tests\Support\Schema\SchemaDoctorHarness;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * O1.2: a populated installation (two bigint spaces with the same row ids, a host prefix and table map, the forum
 * space, retired steps in the journal) survives the install commands run again: rows, DDL, journal and wrapper files
 * stay byte for byte, and the live schema matches what the steps generate.
 */
pest()->group('shared-baseline');

beforeEach(function (): void {
    $this->baseline = new PopulatedBaseline($this->app);
    $this->compiled = $this->baseline->install();
    $this->baseline->populate($this->compiled);
});

afterEach(function (): void {
    $this->baseline->tearDown();
});

/** @return array<string, array{0: int, 1: mixed}> command => [exit code, decoded JSON report] */
function populatedReports(CompiledSchema $compiled): array
{
    $reports = [];
    $reports['status'] = [Artisan::call('chatom:schema:status', ['--json' => true]), json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)];

    foreach (array_keys($compiled->spaces) as $space) {
        $code = Artisan::call('chatom:schema:doctor', ['--space' => $space, '--json' => true]);
        $reports['doctor '.$space] = [$code, json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)];
    }

    return $reports;
}

/** @return list<string> finding kinds of one space other than the definitions the database cannot report */
function populatedStructuralKinds(string $space): array
{
    Artisan::call('chatom:schema:doctor', ['--space' => $space, '--json' => true]);
    $kinds = array_column(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'kind');

    return array_values(array_unique(array_filter($kinds, static fn (string $kind): bool => ! str_ends_with($kind, '-unverified'))));
}

it('holds the populated rows it is compared on', function (): void {
    $counts = $this->baseline->snapshot()['counts'];

    expect($counts['chatom_messages'])->toBe(1)
        ->and($counts['crm_posts'])->toBe(1)
        ->and($counts['crm_roster'])->toBe(1)
        ->and($counts['crm_chat_channels'])->toBe(1)
        ->and($counts['chatom_attachments'])->toBe(1)
        ->and($counts['crm_chat_poll_votes'])->toBe(1)
        ->and($counts['chatom_webhook_deliveries'])->toBe(1)
        ->and($counts['chatom_forum_topics'])->toBe(1)
        ->and($counts['chatom_space_state'])->toBe(1)
        ->and($counts['crm_chat_space_state'])->toBe(1)
        ->and(array_sum($counts))->toBeGreaterThan(30);
});

it('changes no row, DDL, journal entry or wrapper file on a no-op reinstall', function (): void {
    $before = $this->baseline->snapshot();
    $reports = populatedReports($this->compiled);

    expect(Artisan::call('migrate'))->toBe(0);
    expect(Artisan::call('chatom:schema:sync', ['--json' => true]))->toBe(0);
    $sync = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($sync['counts']['written'])->toBe(0)
        ->and($sync['counts']['conflict'])->toBe(0)
        ->and(populatedReports($this->compiled))->toBe($reports)
        ->and($this->baseline->snapshot())->toBe($before);
});

it('reports every planned step of every space as applied', function (): void {
    Artisan::call('chatom:schema:status', ['--json' => true]);
    $rows = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $planned = array_map(static fn ($step): string => $step->migration, $this->compiled->plan());
    $states = array_column(array_filter($rows, static fn (array $row): bool => in_array($row['migration'], $planned, true)), 'state', 'migration');

    expect(array_keys($states))->toEqualCanonicalizing($planned)
        ->and(array_unique(array_values($states)))->toBe(['applied']);
});

it('matches the introspected DDL of every space to the generated step output', function (): void {
    foreach (array_keys($this->compiled->spaces) as $space) {
        expect(populatedStructuralKinds($space))->toBe([], "space {$space}");
    }
});

it('proves the definitions the doctor marks unverified', function (): void {
    if (! SchemaDoctorHarness::provable()) {
        $this->markTestSkipped('This database does not report CHECK/default/collation definitions the doctor can prove (only PostgreSQL 17/18 and MySQL 8.4/9.7 catalogs are proven); their presence is checked by the structural test.');
    }

    foreach (array_keys($this->compiled->spaces) as $space) {
        Artisan::call('chatom:schema:doctor', ['--space' => $space, '--json' => true]);

        expect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR))->toBe([], "space {$space}");
    }
});

it('sees a changed row, schema object and journal entry in the snapshot', function (): void {
    $before = $this->baseline->snapshot();
    DB::table('crm_posts')->where('id', 1)->update(['body' => 'edited']);
    $row = $this->baseline->snapshot();
    Schema::table('crm_chat_channels', static fn (Blueprint $table) => $table->index(['name'], 'crm_chat_channels_probe_idx'));
    $ddl = $this->baseline->snapshot();
    DB::table('migrations')->where('migration', PopulatedBaseline::RETIRED_JOURNAL[0])->update(['batch' => 99]);
    $journal = $this->baseline->snapshot();

    expect(array_keys(array_diff_assoc($row['hashes'], $before['hashes'])))->toBe(['crm_posts'])
        ->and($row['counts'])->toBe($before['counts'])
        ->and($ddl['ddl'])->not->toBe($row['ddl'])
        ->and($ddl['hashes'])->toBe($row['hashes'])
        ->and($journal['journal'])->not->toBe($ddl['journal']);
});
