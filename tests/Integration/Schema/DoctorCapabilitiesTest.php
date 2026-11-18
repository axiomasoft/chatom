<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Tests\Fixtures\Schema\ProofChildStep;
use Chatom\Tests\Support\Schema\CompilesTestSpaces;
use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Chatom\Tests\Support\Schema\SchemaDump;
use Illuminate\Support\Facades\DB;

pest()->group('shared-baseline');

beforeEach(function (): void {
    if (! Harness::provable()) {
        $this->markTestSkipped('the catalog proof covers PostgreSQL 16/17/18 and MySQL 8.4/9.7 only');
    }
    $this->directory = Harness::boot($this->app, CompilesTestSpaces::proofComponents());
    Harness::migrate($this->directory);
});

afterEach(function (): void {
    ProofChildStep::$unknownModifier = false;

    if (property_exists($this, 'directory') && $this->directory !== null) {
        Harness::shutdown($this->directory);
    }
});

/** Verify the complete journal stays unchanged when the relevant step cannot be proven. */
function expectCapabilityRepairRefused(string $table, string $kind, string $component = 'proof', ?string $step = null): void
{
    expect(implode("\n", Harness::findingsFor($table)))->toContain("{$kind} {$table}.");
    $step ??= $table === 'sales_proof_child' ? '2026_10_01_000602_create_proof_child' : '2026_10_01_000601_create_proof';
    $schema = app(CompiledSchema::class);
    $migration = $schema->find('sales', $component, $step)->migration;
    DB::table('migrations')->where('migration', $migration)->delete();
    $before = DB::table('migrations')->orderBy('id')->get()->toArray();

    [$code, $output] = Harness::command('chatom:schema:repair', ['--space' => 'sales', '--component' => $component, '--step' => $step]);

    expect($code)->toBe(1)->and($output)->toContain('does not match the database')
        ->and(DB::table('migrations')->orderBy('id')->get()->toArray())->toEqual($before);
}

/** The fresh/upgraded oracle must also retain the physical difference rejected by repair. */
function alterCapabilitySchema(Closure $alter): void
{
    $before = SchemaDump::normalize(DB::connection('testing'), 'sales_');
    $alter();
    expect(SchemaDump::normalize(DB::connection('testing'), 'sales_'))->not->toBe($before);
}

it('starts from provable columns, an ordinary index, CHECK and foreign key', function (): void {
    expect(Harness::findingsFor('sales_proof'))->toBe([]);
});

it('refuses changed physical column shapes without changing the journal', function (string $postgres, string $mysql, string $kind): void {
    alterCapabilitySchema(static fn () => DB::statement(Harness::driver() === 'pgsql' ? $postgres : $mysql));
    expectCapabilityRepairRefused('sales_proof', $kind);
})->with([
    'varchar length' => ['alter table sales_proof alter column label type varchar(1)', 'alter table sales_proof modify label varchar(1) not null', 'column-type'],
    'decimal scale' => ['alter table sales_proof alter column price type numeric(8,3)', 'alter table sales_proof modify price decimal(8,3) unsigned not null', 'column-type'],
    'timestamp precision' => ['alter table sales_proof alter column seen_at type timestamp(6)', 'alter table sales_proof modify seen_at datetime(6) null', 'column-type'],
    'collation' => ['alter table sales_proof alter column label type varchar(32) collate "C"', 'alter table sales_proof modify label varchar(32) collate utf8mb4_bin not null', 'column-collation'],
]);

it('refuses a CHECK that kept its name but changed its expression', function (string $expression): void {
    alterCapabilitySchema(static fn () => Harness::redefineConstraint('sales_proof', 'c', 'check ('.$expression.')'));
    expectCapabilityRepairRefused('sales_proof', 'object-definition');
})->with(['amount >= 1', 'amount >= -1']);

it('refuses an unsupported CHECK expression even with the same name', function (): void {
    alterCapabilitySchema(static fn () => Harness::redefineConstraint('sales_proof', 'c', 'check (true)'));
    expectCapabilityRepairRefused('sales_proof', 'object-definition-unverified');
});

it('refuses a foreign key that kept its name but changed an action', function (string $definition): void {
    alterCapabilitySchema(static fn () => Harness::redefineConstraint('sales_proof_child', 'f', $definition));
    expectCapabilityRepairRefused('sales_proof_child', 'foreign-key-shape');
})->with([
    'ON DELETE' => ['foreign key (fixture_id) references sales_fixture (id) on delete restrict'],
    'ON UPDATE' => ['foreign key (fixture_id) references sales_fixture (id) on delete cascade on update cascade'],
]);

it('refuses PostgreSQL foreign key modifiers without changing the journal', function (string $definition): void {
    if (Harness::driver() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL constraint modifiers');
    }
    alterCapabilitySchema(static fn () => Harness::redefineConstraint('sales_proof_child', 'f', $definition));
    expectCapabilityRepairRefused('sales_proof_child', 'foreign-key-definition-unverified');
})->with([
    'deferrable immediate' => ['foreign key (fixture_id) references sales_fixture (id) on delete cascade deferrable initially immediate'],
    'deferrable deferred' => ['foreign key (fixture_id) references sales_fixture (id) on delete cascade deferrable initially deferred'],
    'NOT VALID' => ['foreign key (fixture_id) references sales_fixture (id) on delete cascade not valid'],
    'MATCH FULL' => ['foreign key (fixture_id) references sales_fixture (id) match full on delete cascade'],
    'delete-column subset' => ['foreign key (fixture_id) references sales_fixture (id) on delete set null (fixture_id)'],
]);

it('refuses PostgreSQL CHECK validation and inheritance modifiers', function (string $modifier, string $kind): void {
    if (Harness::driver() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL constraint modifiers');
    }
    alterCapabilitySchema(static fn () => Harness::redefineConstraint('sales_proof', 'c', 'check (amount >= 0) '.$modifier));
    expectCapabilityRepairRefused('sales_proof', $kind);
})->with([
    ['not valid', 'object-definition'],
    ['no inherit', 'object-definition-unverified'],
]);

it('refuses MySQL unsigned drift for integer and decimal columns', function (string $column, string $type): void {
    if (Harness::driver() !== 'mysql') {
        $this->markTestSkipped('MySQL unsigned physical types');
    }
    alterCapabilitySchema(static fn () => DB::statement("alter table sales_proof modify {$column} {$type} not null"));
    expectCapabilityRepairRefused('sales_proof', 'column-type');
})->with([['quota', 'int'], ['price', 'decimal(8,2)']]);

it('refuses a MySQL CHECK that is NOT ENFORCED', function (): void {
    if (Harness::driver() !== 'mysql') {
        $this->markTestSkipped('MySQL CHECK enforcement');
    }
    $name = Harness::constraintName('sales_proof', 'c');
    alterCapabilitySchema(static fn () => DB::statement("alter table sales_proof alter check `{$name}` not enforced"));
    expectCapabilityRepairRefused('sales_proof', 'object-definition');
});

it('refuses missing actual action metadata through the repair command', function (): void {
    $connection = DB::connection('testing');
    $original = $connection->getPostProcessor();
    $processor = Mockery::mock($original);
    $processor->shouldReceive('processForeignKeys')->andReturnUsing(static function (array $rows) use ($original): array {
        $keys = $original->processForeignKeys($rows);
        foreach ($keys as &$key) {
            unset($key['on_update']);
        }

        return $keys;
    });
    $connection->setPostProcessor($processor);

    try {
        expectCapabilityRepairRefused('sales_proof_child', 'foreign-key-definition-unverified');
    } finally {
        $connection->setPostProcessor($original);
    }
});

it('refuses an unknown expected FK modifier even when the grammar ignored it', function (): void {
    ProofChildStep::$unknownModifier = true;
    expectCapabilityRepairRefused('sales_proof_child', 'foreign-key-definition-unverified');
});

it('keeps primary and unique modifiers unverified and refuses repair', function (string $modifier): void {
    Harness::shutdown($this->directory);
    $this->directory = Harness::boot($this->app);
    Harness::migrate($this->directory);

    if (Harness::driver() === 'pgsql') {
        $key = $modifier === 'primary' ? 'sales_rich_pkey' : 'sales_rich_code_uq';
        $definition = $modifier === 'primary' ? 'primary key (id) deferrable initially deferred' : 'unique nulls not distinct (code)';
        alterCapabilitySchema(static function () use ($key, $definition): void {
            DB::statement('alter table sales_rich drop constraint "'.$key.'"');
            DB::statement('alter table sales_rich add constraint "'.$key.'" '.$definition);
        });
    } else {
        alterCapabilitySchema(static fn () => DB::statement($modifier === 'primary'
            ? 'alter table sales_rich drop primary key, add primary key (id desc)'
            : 'alter table sales_rich drop index sales_rich_code_uq, add unique index sales_rich_code_uq (code(8))'));
    }
    expectCapabilityRepairRefused('sales_rich', 'index-definition-unverified', 'rich', '2026_10_01_000401_create_rich');
})->with(['primary', 'unique']);
