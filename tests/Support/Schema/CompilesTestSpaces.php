<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Schema;

use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Tests\Fixtures\Schema\ChildStep;
use Chatom\Tests\Fixtures\Schema\FailingStep;
use Chatom\Tests\Fixtures\Schema\FixtureComponent;
use Chatom\Tests\Fixtures\Schema\FixtureStep;
use Chatom\Tests\Fixtures\Schema\ProofChildStep;
use Chatom\Tests\Fixtures\Schema\ProofStep;
use Chatom\Tests\Fixtures\Schema\RichStep;
use Chatom\Tests\Fixtures\Schema\StateStep;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Compiles fixture schema components over the test connection and binds the result, so the runner, the files and the
 * commands see a plan without the product baseline. Spaces other than the default one get their own table prefix.
 */
final class CompilesTestSpaces
{
    private static ?Application $fixtureApp = null;

    private static ?CompiledSchema $baseline = null;

    /**
     * @param  list<string>  $spaces  non-default space ids; each gets prefix = id and the ulid strategy
     * @param  list<SchemaComponent>|null  $components  defaults to {@see self::components()}
     */
    public static function bind(Application $app, array $spaces = ['sales'], ?array $components = null, bool $withDefault = false): CompiledSchema
    {
        if (self::$fixtureApp !== $app) {
            self::$fixtureApp = $app;
            self::$baseline = $app->make(CompiledSchema::class);
        }
        $config = $app['config']->get('database.connections.testing');
        $identities = ['testing' => ConnectionIdentity::of('testing', $config)];
        $prefix = is_string($config['prefix'] ?? null) ? $config['prefix'] : '';

        $list = $withDefault ? [new SchemaSpace('default', true, 'testing', $prefix, IdStrategy::Uuid7, 'chatom')] : [];

        foreach ($spaces as $id) {
            $list[] = new SchemaSpace($id, false, 'testing', $prefix, IdStrategy::Ulid, $id);
        }

        $compiled = (new SchemaCompiler)->compile($components ?? self::components(), $list, $identities);

        $app->instance(CompiledSchema::class, $compiled);

        return $compiled;
    }

    /**
     * Drops what the fixture components created for the given spaces and forgets their journal rows. SQLite in-memory
     * starts every test empty; a real server keeps DDL between tests.
     *
     * @param  list<string>  $spaces
     */
    public static function reset(array $spaces = ['sales', 'crm']): void
    {
        foreach ($spaces as $id) {
            foreach (['proof_child', 'proof', 'broken', 'rich', 'notes', 'fixture', 'space_state'] as $logical) {
                Schema::dropIfExists($id.'_'.$logical);
            }

            if (Schema::hasTable('migrations')) {
                DB::table('migrations')->where('migration', 'like', "%_chatom_{$id}_%")->delete();
            }
        }

        if (self::$fixtureApp !== null && self::$baseline !== null) {
            self::$fixtureApp->instance(CompiledSchema::class, self::$baseline);
            self::$fixtureApp = null;
            self::$baseline = null;
        }
    }

    public static function directory(Application $app): string
    {
        $directory = sys_get_temp_dir().'/chatom-schema-test-'.getmypid().'-'.bin2hex(random_bytes(4));
        (new Filesystem)->deleteDirectory($directory);
        $app->instance(SchemaPaths::class, new SchemaPaths($directory));

        return $directory;
    }

    /** @return list<SchemaComponent> core (its primary keys stay unverified) and tables of catalog-provable shapes only */
    public static function proofComponents(): array
    {
        return [
            new FixtureComponent('core', ['space_state', 'fixture'], [
                '2026_10_01_000001_create_space_state' => StateStep::class,
                '2026_10_01_000002_create_fixture' => FixtureStep::class,
            ]),
            new FixtureComponent('proof', ['proof', 'proof_child'], [
                '2026_10_01_000601_create_proof' => ProofStep::class,
                '2026_10_01_000602_create_proof_child' => ProofChildStep::class,
            ], ['core']),
        ];
    }

    /** @return list<SchemaComponent> the default components plus `rich` (index, unique, FK, CHECK) and `broken` (fails on demand) */
    public static function richComponents(): array
    {
        FailingStep::$failing = false;

        return [
            ...self::components(),
            new FixtureComponent('rich', ['rich'], ['2026_10_01_000401_create_rich' => RichStep::class], ['core']),
            new FixtureComponent('broken', ['broken'], ['2026_10_01_000501_create_broken' => FailingStep::class], ['core']),
        ];
    }

    /** @return list<SchemaComponent> core (space_state, fixture) and a dependent child component */
    public static function components(): array
    {
        return [
            new FixtureComponent('core', ['space_state', 'fixture'], [
                '2026_10_01_000001_create_space_state' => StateStep::class,
                '2026_10_01_000002_create_fixture' => FixtureStep::class,
            ]),
            new FixtureComponent('notes', ['notes'], ['2026_10_01_000301_create_notes' => ChildStep::class], ['core']),
        ];
    }
}
