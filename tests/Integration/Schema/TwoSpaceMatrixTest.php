<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Poll\Internal\Schema\PollSchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\PlannedStep;
use Chatom\Schema\Internal\Data\SchemaFinding;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\SchemaComparator;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Schema\Internal\Services\SchemaDoctor;
use Chatom\Schema\Internal\Services\SchemaInspector;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Fixtures\Schema\FailingStep;
use Chatom\Tests\Fixtures\Schema\FixtureComponent;
use Chatom\Tests\Fixtures\Schema\FixtureStep;
use Chatom\Tests\Fixtures\Schema\StateStep;
use Chatom\Tests\Support\Schema\CompilesTestSpaces;
use Chatom\Tests\Support\Schema\SchemaDdl;
use Chatom\Tests\Support\Schema\SchemaDoctorHarness;
use Chatom\Tests\Support\Schema\SchemaDump;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

pest()->group('shared-baseline');

const MATRIX_CHANNEL = ['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => '1'];

afterEach(function (): void {
    SchemaDump::dropPrefixed(DB::connection('testing'), 'tsm');
    SchemaDump::dropPrefixed(DB::connection('testing'), 'crm_chat');
    IsolatedSpaceDatabase::tearDown();
    CompilesTestSpaces::reset(['a', 'b']);
    SchemaDoctorHarness::resetApplication();
});

/** @param  list<SchemaSpace>  $spaces */
function matrixMigrate(array $spaces): CompiledSchema
{
    $compiled = SchemaDdl::compile($spaces);
    $runner = new SchemaStepRunner($compiled, app('db'));

    foreach ($compiled->plan() as $step) {
        $runner->up($step->space, $step->component, $step->step);
    }

    return $compiled;
}

/** @return list<string> finding kinds, including unverified ones on the supported PostgreSQL/MySQL families */
function matrixStructuralKinds(CompiledSchema $compiled, string $space): array
{
    $doctor = new SchemaDoctor($compiled, new SchemaStepRunner($compiled, app('db')), new SchemaInspector, new SchemaComparator);
    $journal = array_map(static fn (PlannedStep $step): string => $step->migration, $compiled->plan($space));
    $kinds = array_map(static fn (SchemaFinding $finding): string => $finding->kind, $doctor->inspect($space, $journal));

    $connection = DB::connection($compiled->space($space)?->connection);
    $version = $connection->getServerVersion();
    $provable = ($connection->getDriverName() === 'pgsql' && (str_starts_with($version, '16.') || str_starts_with($version, '17.') || str_starts_with($version, '18.')))
        || ($connection->getDriverName() === 'mysql' && (str_starts_with($version, '8.4.') || str_starts_with($version, '9.7.')));

    return array_values(array_unique($provable ? $kinds : array_filter($kinds, static fn (string $kind): bool => ! str_ends_with($kind, '-unverified'))));
}

it('M1: two spaces in one database migrate independently and stay isolated', function (): void {
    $spaces = [
        new SchemaSpace('a', false, 'testing', '', IdStrategy::Ulid, 'tsm_a'),
        new SchemaSpace('b', false, 'testing', '', IdStrategy::Ulid, 'tsm_b'),
    ];
    $compiled = matrixMigrate($spaces);
    $db = DB::connection('testing');
    $db->table('tsm_a_channels')->insert(['id' => str_repeat('A', 26), ...MATRIX_CHANNEL]);
    $db->table('tsm_a_messages')->insert(['id' => str_repeat('M', 26), 'channel_id' => str_repeat('A', 26), 'position' => 1, 'position_source' => 'commit', 'sender_type' => 'user', 'sender_id' => '1', 'type' => 'text', 'status' => 'sent']);

    expect(matrixStructuralKinds($compiled, 'a'))->toBe([])
        ->and(matrixStructuralKinds($compiled, 'b'))->toBe([])
        ->and($db->table('tsm_a_messages')->count())->toBe(1)
        ->and($db->table('tsm_b_messages')->count())->toBe(0)
        ->and($db->table('tsm_b_channels')->count())->toBe(0);
});

it('M2: different connections with the same table prefix do not collide', function (): void {
    config()->set('database.connections.matrix_second', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
    matrixMigrate([
        new SchemaSpace('a', false, 'testing', '', IdStrategy::Ulid, 'tsm_same'),
        new SchemaSpace('b', false, 'matrix_second', '', IdStrategy::Ulid, 'tsm_same'),
    ]);
    DB::connection('testing')->table('tsm_same_channels')->insert(['id' => str_repeat('A', 26), ...MATRIX_CHANNEL]);

    expect(DB::connection('testing')->table('tsm_same_channels')->count())->toBe(1)
        ->and(DB::connection('matrix_second')->table('tsm_same_channels')->count())->toBe(0)
        ->and(Schema::connection('matrix_second')->hasTable('tsm_same_messages'))->toBeTrue();
});

it('M3: a prefixed space with its own models stores a titled channel, and an alias stores in its owner tables', function (): void {
    $crm = (new Space)->id('crm')->channelType('messaging')->tablePrefix('crm_chat')->models(['channel' => MatrixCrmChannel::class]);
    $alias = (new Space)->id('crm-alias')->aliasOf('default')->channelType('messaging');
    $registry = spaceRegistryFixture(app(SpaceRegistry::class), $crm);
    spaceRegistryFixture($registry, $alias);
    (new SchemaFixtures)->migrate(app(SpaceRegistry::class)->get('crm'));
    SchemaDoctorHarness::migrateApplication();

    $channel = MatrixCrmChannel::query()->create(['id' => '00000000-0000-7000-8000-000000000001', 'title' => 'Prefixed title', ...MATRIX_CHANNEL]);
    $shared = app(SpaceRegistry::class)->get('crm-alias')->model('channel')::query()->create(['id' => '00000000-0000-7000-8000-000000000002', 'title' => 'Alias title', ...MATRIX_CHANNEL]);

    expect($channel->fresh()->title)->toBe('Prefixed title')
        ->and($channel->chatomSpaceId())->toBe('crm')
        ->and(DB::table('crm_chat_channels')->where('title', 'Prefixed title')->exists())->toBeTrue()
        ->and($shared->chatomSpaceId())->toBe('default')
        ->and(DB::table('chatom_channels')->where('title', 'Alias title')->exists())->toBeTrue()
        ->and(DB::table('crm_chat_channels')->count())->toBe(1);
});

it('M4: uuid and bigint spaces use their key types and keep their foreign keys', function (): void {
    $compiled = matrixMigrate([
        new SchemaSpace('a', false, 'testing', '', IdStrategy::Uuid7, 'tsm_a'),
        new SchemaSpace('b', false, 'testing', '', IdStrategy::Bigint, 'tsm_b'),
    ]);
    $builder = DB::connection('testing')->getSchemaBuilder();
    $key = static fn (string $table): array => collect($builder->getColumns($table))->firstWhere('name', 'id');
    $channelKey = static fn (string $table): ?array => collect($builder->getForeignKeys($table))->firstWhere('foreign_table', str_replace('messages', 'channels', $table));

    expect($key('tsm_a_channels')['auto_increment'])->toBeFalse()
        ->and($key('tsm_b_channels')['auto_increment'])->toBeTrue()
        ->and($key('tsm_a_channels')['type_name'])->not->toBe($key('tsm_b_channels')['type_name'])
        ->and($channelKey('tsm_a_messages'))->not->toBeNull()
        ->and($channelKey('tsm_b_messages'))->not->toBeNull()
        ->and(matrixStructuralKinds($compiled, 'a'))->toBe([])
        ->and(matrixStructuralKinds($compiled, 'b'))->toBe([]);
});

it('M5: spaces with different features have the same schema', function (): void {
    matrixMigrate([
        new SchemaSpace('a', false, 'testing', '', IdStrategy::Ulid, 'tsm_a'),
        new SchemaSpace('b', false, 'testing', '', IdStrategy::Ulid, 'tsm_b'),
    ]);
    // `b` runs with reactions off; the compiled schema has no feature input, so both spaces own the same objects.
    $normalize = static fn (string $prefix): string => str_replace($prefix, 'P', SchemaDump::normalize(DB::connection('testing'), $prefix));

    expect($normalize('tsm_b'))->toBe($normalize('tsm_a'));
});

it('M6: a component added later gives the same schema as installing it at once', function (): void {
    $connection = DB::connection('testing');
    $space = static fn (): SchemaSpace => new SchemaSpace('a', false, 'testing', '', IdStrategy::Uuid7, 'tsm_a');
    $compile = static fn (array $components): CompiledSchema => (new SchemaCompiler)->compile($components, [$space()], ['testing' => ConnectionIdentity::of('testing', config('database.connections.testing'))]);

    $fresh = $compile([new CoreSchemaComponent, new PollSchemaComponent]);
    $runner = new SchemaStepRunner($fresh, app('db'));
    foreach ($fresh->plan() as $step) {
        $runner->up($step->space, $step->component, $step->step);
    }
    $expected = SchemaDump::normalize($connection, 'tsm_a');
    SchemaDump::dropPrefixed($connection, 'tsm_a');

    $core = $compile([new CoreSchemaComponent]);
    $runner = new SchemaStepRunner($core, app('db'));
    $applied = [];
    foreach ($core->plan() as $step) {
        $runner->up($step->space, $step->component, $step->step);
        $applied[] = $step->migration;
    }
    $both = $compile([new CoreSchemaComponent, new PollSchemaComponent]);
    $runner = new SchemaStepRunner($both, app('db'));
    foreach ($both->plan() as $step) {
        if (! in_array($step->migration, $applied, true)) {
            $runner->up($step->space, $step->component, $step->step);
        }
    }

    expect(SchemaDump::normalize($connection, 'tsm_a'))->toBe($expected)->and($expected)->toContain('tsm_a_polls');
});

it('M7: a queued job restores a prefixed-space model with its space and table', function (): void {
    $crm = (new Space)->id('crm')->channelType('messaging')->tablePrefix('crm_chat')->models(['channel' => MatrixCrmChannel::class]);
    spaceRegistryFixture(app(SpaceRegistry::class), $crm);
    (new SchemaFixtures)->migrate(app(SpaceRegistry::class)->get('crm'));
    $channel = MatrixCrmChannel::query()->create(['id' => '00000000-0000-7000-8000-000000000003', ...MATRIX_CHANNEL]);

    $restored = unserialize(serialize(new MatrixChannelJob($channel)))->channel;

    expect($restored)->toBeInstanceOf(MatrixCrmChannel::class)
        ->and($restored->chatomSpaceId())->toBe('crm')
        ->and($restored->getTable())->toBe('crm_chat_channels')
        ->and($restored->getKey())->toBe($channel->getKey());
});

it('M8: a failing step of space B leaves space A intact and a retry completes B', function (): void {
    $components = [
        new FixtureComponent('core', ['space_state', 'fixture'], [
            '2026_10_01_000001_create_space_state' => StateStep::class,
            '2026_10_01_000002_create_fixture' => FixtureStep::class,
        ]),
        new FixtureComponent('broken', ['broken'], ['2026_10_01_000501_create_broken' => FailingStep::class], ['core'], 'b'),
    ];
    CompilesTestSpaces::reset(['a', 'b']);
    CompilesTestSpaces::bind(app(), ['a', 'b'], $components);
    $directory = CompilesTestSpaces::directory(app());
    app('migrator')->path($directory);
    Artisan::call('chatom:schema:sync');

    FailingStep::$failing = true;

    try {
        Artisan::call('migrate', ['--path' => $directory, '--realpath' => true]);
        $failed = null;
    } catch (Throwable $exception) {
        $failed = $exception;
    }

    $journal = static fn (string $space): int => DB::table('migrations')->where('migration', 'like', "%_chatom_{$space}_%")->count();

    expect($failed)->not->toBeNull()
        ->and(Schema::hasTable('a_fixture'))->toBeTrue()
        ->and($journal('a'))->toBe(2)
        ->and(DB::table('migrations')->where('migration', 'like', '%_chatom_b_broken_%')->exists())->toBeFalse();

    Schema::dropIfExists('b_broken');
    FailingStep::$failing = false;

    expect(Artisan::call('migrate', ['--path' => $directory, '--realpath' => true]))->toBe(0)
        ->and(Schema::hasTable('b_broken'))->toBeTrue()
        ->and($journal('a'))->toBe(2);

    (new Filesystem)->deleteDirectory($directory);
});

class MatrixCrmChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm';

    protected string $chatomEntity = 'channels';
}

class MatrixChannelJob implements ShouldQueue
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(public Channel $channel) {}
}
