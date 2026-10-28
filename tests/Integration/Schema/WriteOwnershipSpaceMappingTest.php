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

    foreach ($catalogue->owners() as $owner) {
        foreach ($catalogue->category($owner, 'schema-components') as $component) {
            $components[$component] = $owner;
        }
    }

    foreach (writeOwnershipCompiledMappings() as $space => $mapping) {
        expect($mapping)->not->toBeEmpty();

        foreach ($mapping as $logical => $physical) {
            expect(WriteOwnership::ownerOfMapped($catalogue, $mapping, $physical))->toBe($components[$expected[$logical]], "{$space}: {$physical}");
        }
        // A physical name outside the mapping has no owner here: a wrong mapping never borrows another component's.
        expect(WriteOwnership::ownerOfMapped($catalogue, $mapping, 'unmapped_chat_messages'))->toBeNull();
    }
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
            expect(fn () => app(SchemaStepRunner::class)->up('sales', 'notes', '2026_10_01_000301_create_notes'))
                ->toThrow(SchemaStateException::class, 'Register the package');
            expect(fn () => app(SchemaStepRunner::class)->down('sales', 'notes', '2026_10_01_000301_create_notes'))
                ->toThrow(SchemaStateException::class, 'Register the package');
            expect(DB::table('sales_notes')->get()->all())->toEqual($notes)
                ->and(DB::table('sales_fixture')->get()->all())->toEqual($core)
                ->and(DB::table('migrations')->orderBy('migration')->get()->all())->toEqual($journal);
        }
        app()->instance(CompiledSchema::class, $original);
        expect(Harness::migrate($directory))->toBe(0)
            ->and(DB::table('migrations')->orderBy('migration')->get()->all())->toEqual($journal)
            ->and(DB::table('sales_notes')->get()->all())->toEqual($notes);
        [$code, $output] = Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'core', '--force' => true]);
        expect($code)->toBe(1)->and($output)->toContain('SCHEMA_UNINSTALL_DEPENDENT')
            ->and(DB::table('sales_fixture')->get()->all())->toEqual($core);
        expect(Artisan::call('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'notes', '--force' => true]))->toBe(0)
            ->and(Schema::hasTable('sales_notes'))->toBeFalse()
            ->and(DB::table('sales_fixture')->get()->all())->toEqual($core);
        expect(Harness::migrate($directory))->toBe(0)->and(DB::table('sales_notes')->count())->toBe(0)
            ->and(DB::table('sales_fixture')->get()->all())->toEqual($core);
    } finally {
        app()->instance(CompiledSchema::class, $original ?? app(CompiledSchema::class));
        Harness::shutdown($directory);
    }
});

it('keeps disabled Poll contributions absent while preserving installed data and journal', function (): void {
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
        expect(app(RuntimeDefinitions::class)->plugins->nodes)->not->toHaveKey('chatom.poll')
            ->and(app(CompiledSchema::class)->components)->not->toHaveKey('poll')
            ->and(Schema::hasTable('chatom_polls'))->toBeTrue()
            ->and(DB::table('chatom_polls')->where('id', $poll->getKey())->first())->toEqual($before)
            ->and(DB::table('migrations')->orderBy('migration')->get()->all())->toEqual($journal);
        ChatomConfig::set('chatom.plugins.disabled', []);
        expect(app(RuntimeDefinitions::class)->plugins->nodes)->toHaveKey('chatom.poll')
            ->and(Artisan::call('migrate'))->toBe(0)
            ->and(DB::table('migrations')->orderBy('migration')->get()->all())->toEqual($journal)
            ->and(DB::table('chatom_polls')->where('id', $poll->getKey())->first())->toEqual($before);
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
