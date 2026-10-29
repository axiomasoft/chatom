<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Components\RegistrySchemaComponent;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Schema\FixtureComponent;
use Chatom\Tests\Fixtures\Schema\Registry\EuItemsStep;
use Chatom\Tests\Fixtures\Schema\Registry\ItemsIndexStep;
use Chatom\Tests\Fixtures\Schema\Registry\ItemsStep;
use Chatom\Tests\Fixtures\Schema\Registry\ThreadItemsStep;
use Chatom\Tests\Fixtures\Spaces\LegacyTablesDefaultSpace;
use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

pest()->group('shared-baseline');

/**
 * The schema registry (the `registry` component, default space) keeps one row per applied step with the space id,
 * connection, component, dependencies and tables, so the lifecycle of a component never depends on parsing migration
 * names and survives the package that owned the component.
 */
const REGISTRY_FIXTURE_SPACES = ['sales_eu', 'sales', 'crm', 'crm2'];

beforeEach(function (): void {
    Harness::migrateApplication();
    $this->baseline = app(CompiledSchema::class);
    $this->config = [
        'chatom.plugins.disabled' => config('chatom.plugins.disabled'), 'chatom.default_space' => config('chatom.default_space'),
    ];
    $this->journal = [];
});

afterEach(function (): void {
    app()->instance(CompiledSchema::class, $this->baseline);
    DB::table(registryTable())->whereIn('space', REGISTRY_FIXTURE_SPACES)->delete();
    DB::table(registryTable())->whereIn('migration', $this->journal)->delete();
    DB::table('migrations')->whereIn('migration', $this->journal)->delete();
    ChatomConfig::override($this->config);
    Harness::resetApplication();
});

function registryTable(): string
{
    return app(CompiledSchema::class)->space('default')->table('schema_registry');
}

/** @return array<string, array<string, mixed>> migration => registry row with decoded lists, ordered by migration */
function registryRows(?string $space = null): array
{
    $query = DB::table(registryTable())->orderBy('migration');

    if ($space !== null) {
        $query->where('space', $space);
    }
    $rows = [];

    foreach ($query->get() as $row) {
        $rows[$row->migration] = [
            'space' => $row->space, 'connection' => $row->connection, 'component' => $row->component, 'step' => $row->step,
            'depends_on' => json_decode($row->depends_on, true, flags: JSON_THROW_ON_ERROR),
            'tables' => json_decode($row->tables, true, flags: JSON_THROW_ON_ERROR),
            'applied_at' => (string) $row->applied_at,
        ];
    }

    return $rows;
}

/** @return list<string> chatom migration names in the journal */
function registryJournal(): array
{
    return array_values(array_filter(
        DB::table('migrations')->orderBy('migration')->pluck('migration')->all(),
        static fn (string $name): bool => preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_chatom_/', $name) === 1,
    ));
}

/** @return array{0: int, 1: array<string, array<string, mixed>>} exit code and status rows by migration */
function registryStatus(array $options = []): array
{
    $code = Artisan::call('chatom:schema:status', ['--json' => true, ...$options]);

    return [$code, array_column(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), null, 'migration')];
}

/** @return array{0: int, 1: list<array<string, string>>} exit code and doctor rows */
function registryDoctor(): array
{
    $code = Artisan::call('chatom:schema:doctor', ['--json' => true]);

    return [$code, json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)];
}

/** @param  list<array<string, string>>  $rows */
function registryWarnings(array $rows): array
{
    return array_values(array_filter($rows, static fn (array $row): bool => $row['severity'] === 'warning'));
}

/** Compiles registry + fixture components over the default space of the test application and binds the result. */
function registryGraph(array $spaces, array $components): CompiledSchema
{
    $config = config('database.connections.testing');
    $prefix = is_string($config['prefix'] ?? null) ? $config['prefix'] : '';
    $compiled = (new SchemaCompiler)->compile(
        [new RegistrySchemaComponent, ...$components],
        [new SchemaSpace('default', true, 'testing', $prefix, IdStrategy::Uuid7, 'chatom'), ...array_map(
            static fn (array $space): SchemaSpace => new SchemaSpace($space[0], false, 'testing', $prefix, IdStrategy::Ulid, $space[1], $space[2] ?? []),
            $spaces,
        )],
        ['testing' => ConnectionIdentity::of('testing', $config)],
    );
    app()->instance(CompiledSchema::class, $compiled);

    return $compiled;
}

/** Takes packages out of the application the way `chatom.plugins.disabled` does. */
function registryDisable(array $ids, array $extra = []): void
{
    ChatomConfig::override([
        'chatom.plugins.disabled' => $ids,
        ...$extra,
    ]);
}

it('writes a registry row for every applied step of core, audit, registry and the modules', function (): void {
    $schema = app(CompiledSchema::class);
    $rows = registryRows();
    $byComponent = [];

    foreach ($rows as $row) {
        $byComponent[$row['space']][$row['component']] = true;
    }
    ksort($byComponent);

    expect(array_keys($rows))->toEqualCanonicalizing(registryJournal())
        ->and(array_map(static fn (array $components): array => array_keys($components), array_map(static function (array $components): array {
            ksort($components);

            return $components;
        }, $byComponent)))->toBe([
            'default' => ['attachments', 'audit', 'core', 'poll', 'registry', 'webhooks'],
            'forum' => ['attachments', 'core', 'forum', 'poll', 'webhooks'],
        ]);

    $core = $rows['2026_10_01_000001_chatom_default_core_create_space_state'];
    $forum = $rows['2026_10_01_000401_chatom_forum_forum_create_categories'];

    expect($core['space'])->toBe('default')
        ->and($core['connection'])->toBe('testing')
        ->and($core['component'])->toBe('core')
        ->and($core['step'])->toBe('2026_10_01_000001_create_space_state')
        ->and($core['depends_on'])->toBe([])
        ->and($core['tables'])->toBe(array_map($schema->space('default')->databaseTable(...), $schema->components['core']['tables']))
        ->and($core['applied_at'])->not->toBe('')
        ->and($forum['space'])->toBe('forum')
        ->and($forum['depends_on'])->toBe(['core'])
        ->and($forum['tables'])->toBe(array_map($schema->space('forum')->databaseTable(...), $schema->components['forum']['tables']))
        ->and($rows['2026_10_20_000001_chatom_default_registry_create_schema_registry']['tables'])->toBe([$schema->space('default')->databaseTable('schema_registry')]);
});

it('creates the registry table with the documented columns and index', function (): void {
    $columns = array_column(Schema::getColumns(registryTable()), 'type_name', 'name');
    $indexes = array_column(Schema::getIndexes(registryTable()), 'columns', 'name');

    expect(array_keys($columns))->toBe(['migration', 'space', 'connection', 'component', 'step', 'depends_on', 'tables', 'applied_at'])
        ->and(array_filter($indexes, static fn (array $index): bool => $index === ['space', 'component']))->toHaveCount(1)
        ->and(array_filter(Schema::getIndexes(registryTable()), static fn (array $index): bool => $index['primary']))->toHaveCount(1)
        ->and(array_values(array_filter(Schema::getIndexes(registryTable()), static fn (array $index): bool => $index['primary']))[0]['columns'])->toBe(['migration']);
});

it('records a step the migrator applies after the registry exists and forgets it when the component is uninstalled', function (): void {
    $audit = array_filter(registryRows(), static fn (array $row): bool => $row['component'] === 'audit');
    $others = array_diff_key(registryRows(), $audit);

    expect($audit)->toHaveCount(1);
    expect(Artisan::call('chatom:schema:uninstall', ['--space' => 'default', '--component' => 'audit', '--force' => true]))->toBe(0)
        ->and(registryRows())->toBe($others);

    expect(Artisan::call('migrate'))->toBe(0);
    $again = registryRows();

    expect(array_keys($again))->toEqualCanonicalizing(array_keys([...$others, ...$audit]))
        ->and(array_diff_key($again, $audit))->toBe($others)
        ->and(array_map(static fn (array $row): array => array_diff_key($row, ['applied_at' => 1]), array_intersect_key($again, $audit)))
        ->toBe(array_map(static fn (array $row): array => array_diff_key($row, ['applied_at' => 1]), $audit));
});

it('restores the rows of an installation that applied its steps before the registry with chatom:schema:sync', function (): void {
    $before = registryRows();
    $strip = static fn (array $rows): array => array_map(static fn (array $row): array => array_diff_key($row, ['applied_at' => 1]), $rows);

    DB::table(registryTable())->delete();
    expect(Artisan::call('chatom:schema:sync', ['--check' => true]))->toBe(0)
        ->and(registryRows())->toBe([]);

    expect(Artisan::call('chatom:schema:sync'))->toBe(0)
        ->and($strip(registryRows()))->toBe($strip($before));

    // Idempotent: a row that exists stays as it is, nothing is added twice.
    $migration = array_key_first($before);
    DB::table(registryTable())->where('migration', $migration)->update(['connection' => 'elsewhere']);
    $second = registryRows();

    expect(Artisan::call('chatom:schema:sync'))->toBe(0)
        ->and(registryRows())->toBe($second)
        ->and($second[$migration]['connection'])->toBe('elsewhere');
});

it('reconciles only the steps of the journal and reports how many rows it added', function (): void {
    $steps = ['2026_10_01_000701_create_one' => ItemsStep::class, '2026_10_01_000702_create_two' => ItemsIndexStep::class];
    registryGraph([['crm', 'crm']], [new FixtureComponent('items', ['items_t'], $steps, [], 'crm')]);
    $one = '2026_10_01_000701_chatom_crm_items_create_one';

    expect(app(SchemaStepRunner::class)->reconcileRegistry([$one]))->toBe(1)
        ->and(array_keys(registryRows('crm')))->toBe([$one])
        ->and(app(SchemaStepRunner::class)->reconcileRegistry([$one]))->toBe(0)
        ->and(app(SchemaStepRunner::class)->reconcileRegistry([]))->toBe(0)
        ->and(array_keys(registryRows('crm')))->toBe([$one]);
});

it('shows every step of a package that is not registered as unregistered with exit 0, keeps its data and warns in the doctor', function (): void {
    $forumRows = registryRows('forum');
    $forumSteps = array_filter($forumRows, static fn (array $row): bool => $row['component'] === 'forum');
    $tables = $forumSteps[array_key_first($forumSteps)]['tables'];
    DB::table('chatom_forum_categories')->insert([
        'id' => '0199a000-0000-7000-8000-000000000001', 'slug' => 'kept', 'title' => 'Kept', 'position' => 0,
        'created_at' => '2026-10-19 10:00:00', 'updated_at' => '2026-10-19 10:00:00',
    ]);
    $registry = registryRows();
    $journal = registryJournal();

    registryDisable(['chatom.forum']);

    [$code, $status] = registryStatus();
    $forum = array_filter($status, static fn (array $row): bool => $row['space'] === 'forum');
    $rest = array_filter($status, static fn (array $row): bool => $row['space'] !== 'forum');

    // The forum space disappears with the package, so every step of that space is unregistered, whichever component wrote it.
    expect($code)->toBe(0)
        ->and(app(CompiledSchema::class)->space('forum'))->toBeNull()
        ->and(array_keys($forum))->toEqualCanonicalizing(array_keys($forumRows))
        ->and(array_unique(array_column($forum, 'state')))->toBe(['unregistered'])
        ->and(array_unique(array_column($forum, 'space')))->toBe(['forum'])
        ->and($forum[array_key_first($forumSteps)]['component'])->toBe('forum')
        ->and($forum[array_key_first($forumSteps)]['tables'])->toBe($tables)
        ->and($forum[array_key_first($forumSteps)]['connection'])->toBe('testing')
        ->and(array_unique(array_column($rest, 'state')))->toBe(['applied']);

    [$doctorCode, $doctor] = registryDoctor();
    $errors = array_filter($doctor, static fn (array $row): bool => $row['severity'] === 'error');
    $warnings = array_column(registryWarnings($doctor), 'finding');

    expect($warnings)->toContain(sprintf(
        'SCHEMA_COMPONENT_UNREGISTERED [forum] forum: package not registered; %d tables kept (%s). Reinstall the package, or run chatom:schema:uninstall --space=forum --component=forum --force while it is installed.',
        count($tables), implode(', ', $tables),
    ))
        ->and($warnings)->toHaveCount(5)
        ->and(array_unique(array_column(registryWarnings($doctor), 'kind')))->toBe(['SCHEMA_COMPONENT_UNREGISTERED'])
        ->and(array_filter($errors, static fn (array $row): bool => $row['kind'] === 'unexpected-table'))->toBe([])
        ->and($doctorCode)->toBe($errors === [] ? 0 : 1);

    // migrate and schema:sync never touch the unregistered component: the data, the journal and the registry stay.
    expect(Artisan::call('migrate'))->toBe(0)
        ->and(Artisan::call('chatom:schema:sync'))->toBe(0)
        ->and(DB::table('chatom_forum_categories')->where('slug', 'kept')->count())->toBe(1)
        ->and(registryJournal())->toBe($journal)
        ->and(registryRows())->toBe($registry);

    // Registering the package again: applied, journal +0, registry unchanged.
    ChatomConfig::override($this->config);
    [$againCode, $again] = registryStatus();

    expect($againCode)->toBe(0)
        ->and(array_unique(array_column($again, 'state')))->toBe(['applied'])
        ->and(registryJournal())->toBe($journal)
        ->and(registryRows())->toBe($registry);
});

it('registers the retired steps of the journal with their component, so they are unregistered with it and not orphaned', function (): void {
    $pollRetired = '2026_10_01_000301_chatom_default_poll_create_poll_extensions';
    $coreRetired = '2026_10_07_000001_chatom_default_core_drop_reply_count';
    $this->journal = [$pollRetired, $coreRetired];
    DB::table('migrations')->insert([['migration' => $pollRetired, 'batch' => 99], ['migration' => $coreRetired, 'batch' => 99]]);
    $before = registryRows();
    $pollTables = array_values(array_filter($before, static fn (array $row): bool => $row['space'] === 'default' && $row['component'] === 'poll'))[0]['tables'];

    // An installation from before the registry has the retired ledger rows too; --check writes nothing.
    expect(Artisan::call('chatom:schema:sync', ['--check' => true]))->toBe(0)
        ->and(registryRows())->toBe($before);

    expect(Artisan::call('chatom:schema:sync'))->toBe(0);
    $rows = registryRows();

    expect(array_keys(array_diff_key($rows, $before)))->toEqualCanonicalizing([$pollRetired, $coreRetired])
        ->and($rows[$pollRetired])->toMatchArray([
            'space' => 'default', 'connection' => 'testing', 'component' => 'poll', 'step' => '2026_10_01_000301_create_poll_extensions',
            'depends_on' => ['core'], 'tables' => $pollTables,
        ])
        ->and($rows[$coreRetired])->toMatchArray(['space' => 'default', 'component' => 'core', 'step' => '2026_10_07_000001_drop_reply_count', 'depends_on' => []])
        ->and(app(SchemaStepRunner::class)->reconcileRegistry(registryJournal()))->toBe(0)
        ->and(registryRows())->toBe($rows);

    // While the package is registered a retired step is neither listed nor orphaned.
    [$code, $status] = registryStatus();

    expect($code)->toBe(0)
        ->and(array_unique(array_column($status, 'state')))->toBe(['applied'])
        ->and($status)->not->toHaveKeys([$pollRetired, $coreRetired]);

    registryDisable(['chatom.poll']);
    [$offCode, $off] = registryStatus();

    // Without the package the retired step is part of the unregistered component (exit 0), the core one stays hidden.
    expect($offCode)->toBe(0)
        ->and($off[$pollRetired])->toMatchArray([
            'state' => 'unregistered', 'space' => 'default', 'component' => 'poll', 'step' => '2026_10_01_000301_create_poll_extensions',
            'connection' => 'testing', 'tables' => $pollTables,
        ])
        ->and($off)->not->toHaveKey($coreRetired)
        ->and(array_filter($off, static fn (array $row): bool => $row['state'] === 'orphaned'))->toBe([]);

    [, $doctor] = registryDoctor();

    expect(array_column(registryWarnings($doctor), 'finding'))->toContain(sprintf(
        'SCHEMA_COMPONENT_UNREGISTERED [default] poll: package not registered; %d tables kept (%s). Reinstall the package, or run chatom:schema:uninstall --space=default --component=poll --force while it is installed.',
        count($pollTables), implode(', ', $pollTables),
    ));

    ChatomConfig::override($this->config);

    // Uninstalling the component takes its retired row with it, so nothing stale keeps a dependency alive.
    expect(Artisan::call('chatom:schema:uninstall', ['--space' => 'default', '--component' => 'poll', '--force' => true]))->toBe(0)
        ->and(array_filter(registryRows(), static fn (array $row): bool => $row['space'] === 'default' && $row['component'] === 'poll'))->toBe([])
        ->and(registryRows())->toBe(array_diff_key($rows, array_filter($rows, static fn (array $row): bool => $row['space'] === 'default' && $row['component'] === 'poll')));

    expect(Artisan::call('migrate'))->toBe(0)
        ->and(Schema::hasTable('chatom_polls'))->toBeTrue();
});

it('keeps spaces and components with underscores apart in the registry', function (): void {
    $comments = '2026_10_01_000711_create_thread_items';
    $euComments = '2026_10_01_000712_create_eu_items';
    $components = [
        new FixtureComponent('comments', ['thread_items'], [$comments => ThreadItemsStep::class], [], 'sales_eu'),
        new FixtureComponent('eu_comments', ['eu_items'], [$euComments => EuItemsStep::class], [], 'sales'),
    ];
    registryGraph([['sales_eu', 'sales_eu'], ['sales', 'sales']], $components);
    $first = '2026_10_01_000711_chatom_sales_eu_comments_create_thread_items';
    $second = '2026_10_01_000712_chatom_sales_eu_comments_create_eu_items';
    $this->journal = [$first, $second];
    DB::table('migrations')->insert([['migration' => $first, 'batch' => 99], ['migration' => $second, 'batch' => 99]]);

    app(SchemaStepRunner::class)->recordInRegistry('sales_eu', 'comments', $comments);
    app(SchemaStepRunner::class)->recordInRegistry('sales', 'eu_comments', $euComments);
    $rows = registryRows();

    expect([$rows[$first]['space'], $rows[$first]['component']])->toBe(['sales_eu', 'comments'])
        ->and([$rows[$second]['space'], $rows[$second]['component']])->toBe(['sales', 'eu_comments'])
        ->and($rows[$first]['tables'])->toBe(['sales_eu_thread_items'])
        ->and($rows[$second]['tables'])->toBe(['sales_eu_items']);

    [, $registered] = registryStatus();

    expect([$registered[$first]['state'], $registered[$first]['space'], $registered[$first]['component']])->toBe(['applied-without-file', 'sales_eu', 'comments'])
        ->and([$registered[$second]['state'], $registered[$second]['space'], $registered[$second]['component']])->toBe(['applied-without-file', 'sales', 'eu_comments']);

    app()->instance(CompiledSchema::class, $this->baseline);
    [$code, $status] = registryStatus();

    expect($code)->toBe(0)
        ->and([$status[$first]['state'], $status[$first]['space'], $status[$first]['component'], $status[$first]['step']])->toBe(['unregistered', 'sales_eu', 'comments', $comments])
        ->and([$status[$second]['state'], $status[$second]['space'], $status[$second]['component'], $status[$second]['step']])->toBe(['unregistered', 'sales', 'eu_comments', $euComments])
        ->and(array_keys(registryStatus(['--space' => 'sales'])[1]))->toBe([$second]);
});

it('keeps the original space id and the custom table map of a space that was renamed', function (): void {
    $step = '2026_10_01_000721_create_items';
    $items = new FixtureComponent('items', ['items_t'], [$step => ItemsStep::class]);
    registryGraph([['crm', 'crm_chat', ['items_t' => 'crm_custom_items']]], [$items]);
    $migration = '2026_10_01_000721_chatom_crm_items_create_items';
    app(SchemaStepRunner::class)->recordInRegistry('crm', 'items', $step);

    expect(registryRows('crm')[$migration]['tables'])->toBe(['crm_custom_items']);

    // The host renames the space id: the old id is gone from the compiled graph, the registry still has it.
    registryGraph([['crm2', 'crm2_chat']], [$items]);
    [, $status] = registryStatus();

    expect($status[$migration])->toMatchArray(['state' => 'unregistered', 'space' => 'crm', 'component' => 'items', 'step' => $step, 'connection' => 'testing', 'tables' => ['crm_custom_items']])
        ->and($status['2026_10_01_000721_chatom_crm2_items_create_items']['state'])->toBe('missing-file');

    [, $doctor] = registryDoctor();

    expect(array_column(registryWarnings($doctor), 'finding'))->toContain(
        'SCHEMA_COMPONENT_UNREGISTERED [crm] items: package not registered; 1 tables kept (crm_custom_items). Reinstall the package, or run chatom:schema:uninstall --space=crm --component=items --force while it is installed.',
    );
});

it('refuses to uninstall a component another registered component depends on and changes nothing', function (): void {
    $registry = registryRows();
    $journal = registryJournal();

    expect(Artisan::call('chatom:schema:uninstall', ['--space' => 'default', '--component' => 'core', '--force' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('SCHEMA_UNINSTALL_DEPENDENT [default] core is required by attachments, poll')
        ->and(Schema::hasTable('chatom_channels'))->toBeTrue()
        ->and(registryJournal())->toBe($journal)
        ->and(registryRows())->toBe($registry);
});

it('refuses to uninstall a component whose dependent is no longer registered', function (): void {
    $registry = registryRows();
    $journal = registryJournal();

    registryDisable(['chatom.attachments', 'chatom.voice-message', 'chatom.poll', 'chatom.webhooks', 'chatom.forum']);

    $components = array_keys(app(CompiledSchema::class)->components);
    $exit = Artisan::call('chatom:schema:uninstall', ['--space' => 'default', '--component' => 'core', '--force' => true]);
    $output = Artisan::output();
    $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), static fn (string $line): bool => str_contains($line, 'SCHEMA_UNINSTALL_DEPENDENT')));
    $tables = ['chatom_channels' => Schema::hasTable('chatom_channels'), 'chatom_polls' => Schema::hasTable('chatom_polls')];
    $unchanged = ['journal' => registryJournal() === $journal, 'registry' => registryRows() === $registry];
    $status = registryStatus()[0];

    expect($components)->toBe(['audit', 'core', 'registry'])
        ->and($exit)->toBe(1)
        ->and($output)->toContain('SCHEMA_UNINSTALL_DEPENDENT [default] core is required by attachments, poll')
        ->and($tables['chatom_channels'])->toBeTrue()
        ->and($tables['chatom_polls'])->toBeTrue()
        ->and(registryJournal())->toBe($journal)
        ->and(registryRows())->toBe($registry)
        ->and($status)->toBe(0);
    ConformanceProofControl::verify('tests/Integration/Schema/SchemaRegistryTest.php::refuses to uninstall a component whose dependent is no longer registered', 'schema-uninstall-dependent/v1', [
        'registered_components' => $components, 'uninstall_exit' => $exit, 'refusal_lines' => $lines, 'tables_kept' => $tables,
        'unchanged' => $unchanged, 'status_exit' => $status,
        'outcome' => $exit === 0 ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $lines),
    ], $this->dataName() === '' ? null : $this->dataName());
});

it('uninstalls a component nothing depends on and drops its registry rows, then restores them with migrate', function (): void {
    $poll = array_filter(registryRows('default'), static fn (array $row): bool => $row['component'] === 'poll');
    $rest = array_diff_key(registryRows(), $poll);

    expect($poll)->toHaveCount(2)
        ->and(Artisan::call('chatom:schema:uninstall', ['--space' => 'default', '--component' => 'poll', '--force' => true]))->toBe(0)
        ->and(registryRows())->toBe($rest)
        ->and(Schema::hasTable('chatom_polls'))->toBeFalse();

    expect(Artisan::call('migrate'))->toBe(0)
        ->and(array_keys(registryRows()))->toEqualCanonicalizing(array_keys([...$rest, ...$poll]))
        ->and(Schema::hasTable('chatom_polls'))->toBeTrue();
});

it('boots with a table override of a package that is not registered and the doctor warns instead', function (): void {
    registryDisable(['chatom.poll'], ['chatom.default_space' => LegacyTablesDefaultSpace::class]);
    $schema = app(CompiledSchema::class);

    expect($schema->space('default')->tables)->toBe(['polls' => 'legacy_polls', 'pols' => 'legacy_pols'])
        ->and(array_keys($schema->components))->not->toContain('poll');

    [, $doctor] = registryDoctor();

    $findings = array_column(registryWarnings($doctor), 'finding');

    expect(array_column(registryWarnings($doctor), 'kind'))->toEqualCanonicalizing([
        'SCHEMA_COMPONENT_UNREGISTERED', 'SCHEMA_COMPONENT_UNREGISTERED', 'SPACE_TABLE_OVERRIDE_UNKNOWN', 'SPACE_TABLE_OVERRIDE_UNKNOWN',
    ])
        ->and($findings)->toContain('SPACE_TABLE_OVERRIDE_UNKNOWN [default] polls')
        ->toContain('SPACE_TABLE_OVERRIDE_UNKNOWN [default] pols');
});
