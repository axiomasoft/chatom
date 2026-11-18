<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Messages\Models\Message;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\Arch\Support\WriteOwnership;
use Chatom\Tests\Support\Schema\CompilesTestSpaces;
use Chatom\Tests\Support\Schema\SchemaDdl;
use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Chatom\Tests\Support\Schema\SchemaDump;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

pest()->group('shared-baseline');

/**
 * Write ownership follows the compiled component of a logical table, not a physical prefix: this resolves every
 * physical table of a default, a custom-prefix and an alternate-connection space through the real compiled mapping
 * and compares it with the owner the write gate attributes. The static scanner executes no SQL here either.
 *
 * @return array<string, array<string, string>> space => logical => physical
 */
function writeOwnershipCompiledMappings(): array
{
    config()->set('database.connections.ownership_second', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
    $compiled = SchemaDdl::compile([
        new SchemaSpace('default', true, 'testing', '', IdStrategy::Uuid7, 'chatom'),
        new SchemaSpace('crm', false, 'testing', '', IdStrategy::Bigint, 'crm_chat'),
        new SchemaSpace('second', false, 'ownership_second', '', IdStrategy::Ulid, 'crm_chat'),
    ]);
    $logical = array_keys(json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Schema/logical-ownership.json'), true, flags: JSON_THROW_ON_ERROR)['tables']);
    $mappings = [];

    foreach (['default', 'crm', 'second'] as $id) {
        $space = $compiled->space($id);
        expect($space)->not->toBeNull();

        foreach ($logical as $table) {
            $mappings[$id][$table] = $space->table($table);
        }
    }

    return $mappings;
}

it('attributes every physical table of every compiled space to the owner of its logical component', function (): void {
    $catalogue = OwnersCatalogue::repository();
    $expected = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Schema/logical-ownership.json'), true, flags: JSON_THROW_ON_ERROR)['tables'];
    $components = [];
    $proofOwners = [];

    foreach ($catalogue->owners() as $owner) {
        foreach ($catalogue->category($owner, 'schema-components') as $component) {
            $components[$component] = $owner;
        }
    }

    foreach (writeOwnershipCompiledMappings() as $space => $mapping) {
        expect($mapping)->not->toBeEmpty();

        foreach ($mapping as $logical => $physical) {
            $proofOwners[$space]['owners'][$physical] = WriteOwnership::ownerOfMapped($catalogue, $mapping, $physical);
            expect($proofOwners[$space]['owners'][$physical])->toBe($components[$expected[$logical]], "{$space}: {$physical}");
        }
        // A physical name outside the mapping has no owner here: a wrong mapping never borrows another component's.
        $proofOwners[$space]['unmapped'] = WriteOwnership::ownerOfMapped($catalogue, $mapping, 'unmapped_chat_messages');
        expect($proofOwners[$space]['unmapped'])->toBeNull();
    }
    foreach ($proofOwners as &$proofSpace) {
        ksort($proofSpace['owners']);
    }
    unset($proofSpace);
    ConformanceProofControl::verify('tests/Integration/Schema/WriteOwnershipSpaceMappingTest.php::attributes every physical table of every compiled space to the owner of its logical component', 'write-ownership-mapping/v1', [
        ...$proofOwners, 'outcome' => 'accepted', 'diagnostic' => '',
    ], $this->dataName() === '' ? null : $this->dataName());
});

it('keeps the owner under a custom prefix and an alternate connection, and rejects a foreign write there', function (): void {
    $catalogue = OwnersCatalogue::repository();
    $mappings = writeOwnershipCompiledMappings();

    expect($mappings['crm']['messages'])->toBe('crm_chat_messages')
        ->and($mappings['second']['messages'])->toBe('crm_chat_messages')
        ->and(WriteOwnership::ownerOfMapped($catalogue, $mappings['crm'], 'crm_chat_messages'))->toBe('core')
        ->and(WriteOwnership::ownerOfMapped($catalogue, $mappings['second'], $mappings['second']['topics']))->toBe('forum');

    // The same custom-prefix name written from a feature is attributed to core by the scanner.
    $source = <<<'PHP'
<?php

namespace Chatom\Forum\Internal\Persistence;

use Illuminate\Support\Facades\DB;

final class CustomPrefixProbe
{
    public function run(): void
    {
        DB::connection('ownership_second')->table('crm_chat_messages')->where('id', 1)->update(['body' => 'x']);
    }
}
PHP;
    $path = substr($catalogue->directories('src')['forum'], strlen($catalogue->root) + 1).'/Internal/Persistence/CustomPrefixProbe.php';
    $report = WriteOwnership::report($catalogue, [$path => $source]);
    $mine = array_values(array_filter($report['violations'], static fn (string $violation): bool => str_contains($violation, 'CustomPrefixProbe')));

    expect($mine)->toHaveCount(1)
        ->and($mine[0])->toContain('query-update writes physical:crm_chat_messages owned by core, not by forum')
        ->and($mine[0])->toMatch('~CustomPrefixProbe\.php:\d+~');
});

it('preserves populated data through code removal reinstall and dependency refusal', function (): void {
    $proofObservations = [];
    $directory = Harness::boot($this->app, CompilesTestSpaces::components());

    try {
        expect(Harness::migrate($directory))->toBe(0);
        DB::table('sales_fixture')->insert(['id' => str_repeat('A', 26), 'label' => 'core authoritative']);
        DB::table('sales_notes')->insert(['id' => str_repeat('B', 26), 'body' => 'feature authoritative']);
        $journal = DB::table('migrations')->orderBy('migration')->get()->all();
        $core = DB::table('sales_fixture')->get()->all();
        $notes = DB::table('sales_notes')->get()->all();
        $original = app(CompiledSchema::class);
        // Removed component code cannot execute its old migration files in either direction.
        foreach ([['core']] as $available) {
            app()->instance(CompiledSchema::class, new CompiledSchema(
                array_intersect_key($original->components, array_flip($available)), $original->spaces, ['sales' => $available],
            ));
            expect(ConformanceProofControl::observeException(fn () => app(SchemaStepRunner::class)->up('sales', 'notes', '2026_10_01_000301_create_notes'), $proofObservations, 'removed-code-up'))
                ->toThrow(SchemaStateException::class, 'Register the package');
            expect(ConformanceProofControl::observeException(fn () => app(SchemaStepRunner::class)->down('sales', 'notes', '2026_10_01_000301_create_notes'), $proofObservations, 'removed-code-down'))
                ->toThrow(SchemaStateException::class, 'Register the package');
            $proofObservations['after_removed_code'] = ['notes' => DB::table('sales_notes')->get()->all(), 'core' => DB::table('sales_fixture')->get()->all(),
                'journal' => DB::table('migrations')->orderBy('migration')->pluck('migration')->all()];
            expect(DB::table('sales_notes')->get()->all())->toEqual($notes)
                ->and(DB::table('sales_fixture')->get()->all())->toEqual($core)
                ->and(DB::table('migrations')->orderBy('migration')->get()->all())->toEqual($journal);
        }
        app()->instance(CompiledSchema::class, $original);
        $proofObservations['reinstall'] = ['exit' => Harness::migrate($directory), 'journal' => DB::table('migrations')->orderBy('migration')->pluck('migration')->all(),
            'notes' => DB::table('sales_notes')->get()->all()];
        expect($proofObservations['reinstall']['exit'])->toBe(0)
            ->and(DB::table('migrations')->orderBy('migration')->get()->all())->toEqual($journal)
            ->and(DB::table('sales_notes')->get()->all())->toEqual($notes);
        [$code, $output] = Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'core', '--force' => true]);
        $proofObservations['dependent_refusal'] = ['exit' => $code, 'diagnostic_code' => preg_match('/SCHEMA_UNINSTALL_DEPENDENT/', $output, $matched) === 1 ? $matched[0] : null,
            'core' => DB::table('sales_fixture')->get()->all()];
        expect($code)->toBe(1)->and($output)->toContain('SCHEMA_UNINSTALL_DEPENDENT')
            ->and(DB::table('sales_fixture')->get()->all())->toEqual($core);
        $uninstall = Artisan::call('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'notes', '--force' => true]);
        $proofObservations['notes_uninstall'] = ['exit' => $uninstall, 'notes_table' => Schema::hasTable('sales_notes'), 'core' => DB::table('sales_fixture')->get()->all()];
        expect($uninstall)->toBe(0)
            ->and(Schema::hasTable('sales_notes'))->toBeFalse()
            ->and(DB::table('sales_fixture')->get()->all())->toEqual($core);
        $proofObservations['final_migrate'] = ['exit' => Harness::migrate($directory), 'notes_rows' => DB::table('sales_notes')->count(), 'core' => DB::table('sales_fixture')->get()->all()];
        expect($proofObservations['final_migrate']['exit'])->toBe(0)->and($proofObservations['final_migrate']['notes_rows'])->toBe(0)
            ->and(DB::table('sales_fixture')->get()->all())->toEqual($core);
        $proofObservations = json_decode(json_encode($proofObservations, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        ConformanceProofControl::verify('tests/Integration/Schema/WriteOwnershipSpaceMappingTest.php::preserves populated data through code removal reinstall and dependency refusal', 'schema-data-preservation/v1', [
            ...$proofObservations, 'outcome' => $proofObservations['dependent_refusal']['exit'] === 1 ? 'accepted' : 'rejected',
            'diagnostic' => implode("\n", array_unique(array_filter([$proofObservations['removed-code-up']['message'] ?? '', $proofObservations['removed-code-down']['message'] ?? '',
                $proofObservations['dependent_refusal']['diagnostic_code'] ?? '']))),
        ], $this->dataName() === '' ? null : $this->dataName());
    } finally {
        app()->instance(CompiledSchema::class, $original ?? app(CompiledSchema::class));
        Harness::shutdown($directory);
    }
});

it('keeps disabled Poll contributions absent while preserving installed data and journal', function (): void {
    $proofObservations = [];
    Harness::migrateApplication();
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => fakeId('disabled-owner')]);
    $message = Message::query()->create(['channel_id' => $channel->getKey(), 'sender_type' => 'user',
        'sender_id' => fakeId('disabled-owner'), 'type' => 'regular', 'status' => 'sent', 'body' => 'retained']);
    $poll = PollExtension::query()->create(['message_id' => $message->getKey(), 'instance_id' => 'retained', 'version' => 1,
        'data' => ['tallies' => ['A' => 2], 'totalVotes' => 2]]);
    $before = DB::table('chatom_polls')->where('id', $poll->getKey())->first();
    $journal = DB::table('migrations')->orderBy('migration')->get()->all();

    try {
        ChatomConfig::set('chatom.plugins.disabled', ['chatom.poll']);
        $proofObservations['disabled'] = ['plugin_node_present' => array_key_exists('chatom.poll', app(RuntimeDefinitions::class)->plugins->nodes),
            'schema_component_present' => array_key_exists('poll', app(CompiledSchema::class)->components), 'table_exists' => Schema::hasTable('chatom_polls'),
            'row_unchanged' => json_encode(DB::table('chatom_polls')->where('id', $poll->getKey())->first(), JSON_THROW_ON_ERROR) === json_encode($before, JSON_THROW_ON_ERROR),
            'journal_unchanged' => json_encode(DB::table('migrations')->orderBy('migration')->get()->all(), JSON_THROW_ON_ERROR) === json_encode($journal, JSON_THROW_ON_ERROR)];
        expect(app(RuntimeDefinitions::class)->plugins->nodes)->not->toHaveKey('chatom.poll')
            ->and(app(CompiledSchema::class)->components)->not->toHaveKey('poll')
            ->and(Schema::hasTable('chatom_polls'))->toBeTrue()
            ->and(DB::table('chatom_polls')->where('id', $poll->getKey())->first())->toEqual($before)
            ->and(DB::table('migrations')->orderBy('migration')->get()->all())->toEqual($journal);
        ChatomConfig::set('chatom.plugins.disabled', []);
        $proofObservations['reenabled'] = ['plugin_node_present' => array_key_exists('chatom.poll', app(RuntimeDefinitions::class)->plugins->nodes), 'migrate_exit' => Artisan::call('migrate'),
            'journal_unchanged' => json_encode(DB::table('migrations')->orderBy('migration')->get()->all(), JSON_THROW_ON_ERROR) === json_encode($journal, JSON_THROW_ON_ERROR),
            'row_unchanged' => json_encode(DB::table('chatom_polls')->where('id', $poll->getKey())->first(), JSON_THROW_ON_ERROR) === json_encode($before, JSON_THROW_ON_ERROR)];
        expect(app(RuntimeDefinitions::class)->plugins->nodes)->toHaveKey('chatom.poll')
            ->and($proofObservations['reenabled']['migrate_exit'])->toBe(0)
            ->and(DB::table('migrations')->orderBy('migration')->get()->all())->toEqual($journal)
            ->and(DB::table('chatom_polls')->where('id', $poll->getKey())->first())->toEqual($before);
        ConformanceProofControl::verify('tests/Integration/Schema/WriteOwnershipSpaceMappingTest.php::keeps disabled Poll contributions absent while preserving installed data and journal', 'schema-disabled-poll/v1', [
            ...$proofObservations, 'outcome' => 'accepted', 'diagnostic' => '',
        ], $this->dataName() === '' ? null : $this->dataName());
    } finally {
        ChatomConfig::set('chatom.plugins.disabled', []);
        $message->forceDelete();
        $channel->forceDelete();
    }
});

it('isolates named separate and alias spaces on the selected database engine', function (): void {
    $primary = DB::connection('testing');
    $config = config('database.connections.testing');
    $driver = $primary->getDriverName();
    $database = null;
    $providers = config('chatom.spaces', []);
    $secondConfig = $config;

    if ($driver === 'sqlite') {
        $secondConfig['database'] = ':memory:';
    } else {
        TestDatabaseGuard::assertSafeForDestructiveWork($config);
        $database = $primary->getDatabaseName().'_test_p51_'.bin2hex(random_bytes(3)).'_test';
        $quote = $driver === 'mysql' ? '`' : '"';
        $primary->statement('CREATE DATABASE '.$quote.$database.$quote);
        $secondConfig['database'] = $database;
    }
    config()->set('database.connections.p51_separate', $secondConfig);
    $second = DB::connection('p51_separate');

    try {
        expect($second->getDriverName())->toBe($driver);

        if ($driver !== 'sqlite') {
            TestDatabaseGuard::assertSafeForDestructiveWork($secondConfig);
        }
        $spaces = [
            new SchemaSpace('p51_named', false, 'testing', '', IdStrategy::Ulid, 'p51_owned'),
            new SchemaSpace('p51_separate', false, 'p51_separate', '', IdStrategy::Ulid, 'p51_owned'),
        ];
        $compiled = (new SchemaCompiler)->compile(CompilesTestSpaces::components(), $spaces, [
            'testing' => ConnectionIdentity::of('testing', $config),
            'p51_separate' => ConnectionIdentity::of('p51_separate', $secondConfig),
        ]);
        $runner = new SchemaStepRunner($compiled, app('db'));
        foreach ($compiled->plan() as $step) {
            $runner->up($step->space, $step->component, $step->step);
        }
        $primary->table('p51_owned_fixture')->insert(['id' => str_repeat('D', 26), 'label' => 'named owner']);
        $second->table('p51_owned_fixture')->insert(['id' => str_repeat('D', 26), 'label' => 'separate owner']);
        // Use the real compiler to resolve inherited alias storage; the raw registry test helper does not do that.
        ChatomConfig::set('chatom.spaces', [...$providers, P51NamedSpaceProvider::class, P51AliasSpaceProvider::class]);
        $registry = app(SpaceRegistry::class);
        $alias = $registry->get('p51_alias');
        expect($alias->table('fixture'))->toBe($registry->get('p51_named')->table('fixture'))
            ->and($alias->connectionName())->toBe('testing')
            ->and($primary->table($compiled->space('p51_named')->table('fixture'))->value('label'))->toBe('named owner')
            ->and($second->table('p51_owned_fixture')->value('label'))->toBe('separate owner');
        $primary->table($alias->table('fixture'))->update(['label' => 'alias writes owner']);
        expect($primary->table('p51_owned_fixture')->value('label'))->toBe('alias writes owner')
            ->and($second->table('p51_owned_fixture')->value('label'))->toBe('separate owner');
        $before = SchemaDump::normalize($second, 'p51_owned');
        $runner->down('p51_named', 'notes', '2026_10_01_000301_create_notes');
        expect($primary->getSchemaBuilder()->hasTable('p51_owned_notes'))->toBeFalse()
            ->and($second->getSchemaBuilder()->hasTable('p51_owned_notes'))->toBeTrue()
            ->and(SchemaDump::normalize($second, 'p51_owned'))->toBe($before)
            ->and($second->table('p51_owned_fixture')->value('label'))->toBe('separate owner');
        ConformanceProofControl::verify('tests/Integration/Schema/WriteOwnershipSpaceMappingTest.php::isolates named separate and alias spaces on the selected database engine', 'schema-space-isolation/v1', ['owner_label' => $primary->table('p51_owned_fixture')->value('label'), 'other_connection_label' => $second->table('p51_owned_fixture')->value('label'), 'owner_notes_exist' => $primary->getSchemaBuilder()->hasTable('p51_owned_notes'), 'other_notes_exist' => $second->getSchemaBuilder()->hasTable('p51_owned_notes'), 'other_schema_unchanged' => SchemaDump::normalize($second, 'p51_owned') === $before, 'alias_matches_owner' => $alias->table('fixture') === $registry->get('p51_named')->table('fixture'), 'outcome' => 'accepted', 'diagnostic' => '']);
    } finally {
        ChatomConfig::set('chatom.spaces', $providers);
        SchemaDump::dropPrefixed($primary, 'p51_owned');
        DB::purge('p51_separate');

        if ($database !== null) {
            $primary->statement('DROP DATABASE '.$quote.$database.$quote);
        }
        config()->offsetUnset('database.connections.p51_separate');
    }
});

final class P51NamedSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('p51_named')->connection('testing')->tablePrefix('p51_owned')->idStrategy('ulid')->channelType('messaging');
    }
}

final class P51AliasSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('p51_alias')->aliasOf('p51_named')->idStrategy('ulid')->channelType('messaging');
    }
}
