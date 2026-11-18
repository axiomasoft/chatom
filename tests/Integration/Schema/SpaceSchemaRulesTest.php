<?php

declare(strict_types=1);

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\LiveSchemaWriter;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Schema\Internal\Services\SpaceSchemaFactory;
use Chatom\Schema\SpaceSchema;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Schema\CompilesTestSpaces;
use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Chatom\Tests\Support\Schema\SchemaDump;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('fails closed when a populated space changes identity without renaming any objects', function (): void {
    $observations = [];
    $directory = Harness::boot($this->app, CompilesTestSpaces::components());

    try {
        Harness::migrate($directory);
        DB::table('sales_fixture')->insert(['id' => str_repeat('C', 26), 'label' => 'keep original identity']);
        $compiled = app(CompiledSchema::class);
        $old = $compiled->space('sales');
        $renamed = new SchemaSpace('renamed', false, $old->connection, $old->connectionPrefix, $old->idStrategy, $old->tablePrefix);
        $changed = new CompiledSchema($compiled->components, ['renamed' => $renamed], ['renamed' => $compiled->applicable['sales']]);
        $runner = new SchemaStepRunner($changed, app('db'));
        $tables = SchemaDump::normalize(DB::connection('testing'), 'sales_');
        $rows = DB::table('sales_fixture')->get()->all();
        $state = DB::table('sales_space_state')->get()->all();
        $journal = DB::table('migrations')->get()->all();
        expect(ConformanceProofControl::observeException(fn () => $runner->up('renamed', 'notes', '2026_10_01_000301_create_notes'), $observations, 'up'))
            ->toThrow(SchemaStateException::class, 'Restore the original space id [sales]');
        // Down must also refuse: it is not authority to drop the previous identity's table.
        expect(ConformanceProofControl::observeException(fn () => $runner->down('renamed', 'notes', '2026_10_01_000301_create_notes'), $observations, 'down'))
            ->toThrow(SchemaStateException::class, 'Configured space [renamed] uses storage owned by stored space [sales]');
        expect(DB::table('sales_fixture')->get()->all())->toEqual($rows)
            ->and(DB::table('sales_space_state')->get()->all())->toEqual($state)
            ->and(DB::table('migrations')->get()->all())->toEqual($journal)
            ->and(SchemaDump::normalize(DB::connection('testing'), 'sales_'))->toBe($tables);
        ConformanceProofControl::verifyExceptions('tests/Integration/Schema/SpaceSchemaRulesTest.php::fails closed when a populated space changes identity without renaming any objects', 'schema-identity-rejection/v1', $observations);
    } finally {
        Harness::shutdown($directory);
    }
});

/** @param list<string> $owned @param list<string> $referenceable */
function ruleSchema(string $prefix = 'chatom', array $owned = ['fixture'], array $referenceable = ['fixture', 'channels'], string $component = 'fixture'): SpaceSchema
{
    return SpaceSchemaFactory::make(
        new SchemaSpace('default', true, 'testing', '', IdStrategy::Uuid7, $prefix),
        $component,
        $owned,
        $referenceable,
        new LiveSchemaWriter(DB::connection('testing')),
    );
}

it('rejects a fluent index', function (): void {
    $schema = ruleSchema();

    expect(fn () => $schema->create('fixture', static function (Blueprint $t): void {
        $t->string('a')->index();
    }))->toThrow(LogicException::class, 'uses fluent ->index()');
});

it('rejects an unnamed index', function (): void {
    $schema = ruleSchema();

    expect(fn () => $schema->create('fixture', static function (Blueprint $t): void {
        $t->string('a');
        $t->index(['a']);
    }))->toThrow(LogicException::class, 'must be declared through SpaceSchema::index()');
});

it('rejects a foreign key whose columns lead no index', function (): void {
    $schema = ruleSchema();

    expect(fn () => $schema->create('fixture', static function (Blueprint $t) use ($schema): void {
        $t->string('channel_id');
        $schema->foreign($t, 'channel_id', 'channels', 'x_fk');
    }))->toThrow(LogicException::class, 'lead no index');
});

it('rejects a table the component does not own', function (): void {
    expect(fn () => ruleSchema()->create('messages', static function (Blueprint $t): void {}))
        ->toThrow(LogicException::class, 'SCHEMA_FOREIGN_TABLE [fixture] touches messages owned by no component');
});

it('rejects a foreign key to a table outside the dependencies', function (): void {
    $proofObservations = [];
    $schema = ruleSchema(component: 'core');

    expect(ConformanceProofControl::observeException(fn () => $schema->create('fixture', static function (Blueprint $t) use ($schema): void {
        $t->string('vote_id')->nullable();
        $schema->index($t, ['vote_id'], 'vote_idx');
        $schema->foreign($t, 'vote_id', 'poll_votes', 'vote_fk');
    }), $proofObservations, 'attempt-1'))->toThrow(LogicException::class, 'SCHEMA_FK_UNDECLARED [core] fixture -> poll_votes: add the owner to dependsOn()');
    ConformanceProofControl::verifyExceptions('tests/Integration/Schema/SpaceSchemaRulesTest.php::rejects a foreign key to a table outside the dependencies', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('allows a declared same-space dependency and enforces its foreign key on real rows', function (): void {
    $proofObservations = [];
    $sqlite = DB::connection()->getDriverName() === 'sqlite';
    $foreignKeys = $sqlite ? (int) DB::scalar('PRAGMA foreign_keys') : null;

    if ($sqlite) {
        Schema::enableForeignKeyConstraints();
    }
    $parent = ruleSchema('p51_fk', ['channels'], ['channels'], 'core');
    $child = ruleSchema('p51_fk', ['fixture'], ['fixture', 'channels'], 'notes');

    try {
        $parent->create('channels', static fn (Blueprint $table) => $parent->key($table));
        $child->create('fixture', static function (Blueprint $table) use ($child): void {
            $child->key($table);
            $child->reference($table, 'channel_id');
            $child->index($table, ['channel_id'], 'channel_idx');
            $child->foreign($table, 'channel_id', 'channels', 'channel_fk');
        });
        $channel = fakeId('declared-parent');
        DB::table('p51_fk_channels')->insert(['id' => $channel]);
        DB::table('p51_fk_fixture')->insert(['id' => fakeId('declared-child'), 'channel_id' => $channel]);
        $proofObservations['child_parent_matches'] = DB::table('p51_fk_fixture')->value('channel_id') === $channel;
        expect(DB::table('p51_fk_fixture')->value('channel_id'))->toBe($channel);
        // On PostgreSQL the failed statement is isolated so the following cleanup can still run.
        $violation = null;
        expect(function () use (&$violation): void {
            try {
                DB::transaction(fn () => DB::table('p51_fk_fixture')->insert([
                    'id' => fakeId('orphan-child'), 'channel_id' => fakeId('missing-parent'),
                ]));
            } catch (QueryException $error) {
                $violation = $error;

                throw $error;
            }
        })->toThrow(QueryException::class);
        $foreignKey = match (DB::connection()->getDriverName()) {
            'pgsql' => ($violation->errorInfo[0] ?? null) === '23503',
            'mysql' => ($violation->errorInfo[1] ?? null) === 1452,
            'sqlite' => str_contains($violation->errorInfo[2] ?? '', 'FOREIGN KEY constraint failed'),
            default => false,
        };
        expect($foreignKey)->toBeTrue();
        $proofObservations['orphan-insert'] = ['class' => $violation::class, 'foreign_key_violation' => $foreignKey];
        $proofObservations['rows_after_orphan'] = DB::table('p51_fk_fixture')->count();
        expect(DB::table('p51_fk_fixture')->count())->toBe(1);
        ConformanceProofControl::verify('tests/Integration/Schema/SpaceSchemaRulesTest.php::allows a declared same-space dependency and enforces its foreign key on real rows', 'schema-declared-dependency/v1', [
            'supported_driver' => in_array(DB::connection()->getDriverName(), ['sqlite', 'pgsql', 'mysql'], true), ...$proofObservations, 'outcome' => 'accepted', 'diagnostic' => '',
        ], $this->dataName() === '' ? null : $this->dataName());
    } finally {
        Schema::dropIfExists('p51_fk_fixture');
        Schema::dropIfExists('p51_fk_channels');

        if ($sqlite && $foreignKeys === 0) {
            Schema::disableForeignKeyConstraints();
        }
    }
});

it('rejects a CHECK literal outside the allowed alphabet', function (): void {
    $schema = ruleSchema();

    expect(fn () => $schema->create('fixture', static function (Blueprint $t) use ($schema): void {
        $t->string('state');
        $schema->checkIn($t, 'state', ['A B']);
    }))->toThrow(LogicException::class, 'CHECK literal');
});

it('truncates a long index name to 63 bytes with an 8-hex suffix', function (): void {
    $prefix = str_repeat('p', 55);
    $schema = ruleSchema($prefix);
    $name = null;

    $schema->create('fixture', static function (Blueprint $t) use ($schema, &$name): void {
        $t->string('a');
        $schema->index($t, ['a'], 'a_long_suffix_idx');
        $name = collect($t->getCommands())->first(static fn ($c): bool => $c->name === 'index')->index;
    });

    expect(strlen($name))->toBe(63)
        ->and($name)->toMatch('/_[0-9a-f]{8}$/')
        ->and(Schema::connection('testing')->hasTable("{$prefix}_fixture"))->toBeTrue();
});

it('keeps a populated space with its stored identity and does not rename its objects', function (): void {
    $directory = Harness::boot($this->app, CompilesTestSpaces::components());

    try {
        Harness::migrate($directory);
        DB::table('sales_fixture')->insert(['id' => str_repeat('C', 26), 'label' => 'keep original identity']);
        $compiled = app(CompiledSchema::class);
        $before = SchemaDump::normalize(DB::connection('testing'), 'sales_');
        $journal = DB::table('migrations')->get()->all();
        Harness::migrate($directory);
        expect(SchemaDump::normalize(DB::connection('testing'), 'sales_'))->toBe($before)
            ->and(DB::table('migrations')->get()->all())->toEqual($journal)
            ->and(DB::table('sales_fixture')->value('label'))->toBe('keep original identity');
        ConformanceProofControl::verify('tests/Integration/Schema/SpaceSchemaRulesTest.php::keeps a populated space with its stored identity and does not rename its objects', 'schema-identity-twin/v1', ['schema_unchanged' => SchemaDump::normalize(DB::connection('testing'), 'sales_') === $before, 'journal_unchanged' => json_encode(DB::table('migrations')->get()->all(), JSON_THROW_ON_ERROR) === json_encode($journal, JSON_THROW_ON_ERROR), 'label' => DB::table('sales_fixture')->value('label'), 'outcome' => 'accepted', 'diagnostic' => '']);
    } finally {
        Harness::shutdown($directory);
    }
});
