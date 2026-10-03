<?php

declare(strict_types=1);

namespace Chatom\Testkit\Contracts;

use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\Plugins;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\PlannedStep;
use Chatom\Schema\Internal\Data\SchemaFinding;
use Chatom\Schema\Internal\Services\SchemaComparator;
use Chatom\Schema\Internal\Services\SchemaDoctor;
use Chatom\Schema\Internal\Services\SchemaInspector;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Facade;
use Orchestra\Testbench\Foundation\Application;
use PHPUnit\Framework\AssertionFailedError;
use ReflectionClass;
use Throwable;

/** Reusable integration checks; providers and the plugin class belong to the consumer. */
abstract class PluginContractTestCase extends PackageTestCase
{
    /** @return class-string<Plugin> */
    abstract protected function plugin(): string;

    protected function graph(): CompiledPluginGraph
    {
        try {
            return (new PluginGraphCompiler)->compile(array_values(array_unique([...Plugins::registered($this->app), $this->plugin()])));
        } catch (InvalidPluginGraphException $exception) {
            self::fail($exception->getMessage());
        }
    }

    public function test_plugin_graph_compiles(): void
    {
        $plugin = $this->plugin();
        $manifest = (new $plugin)->manifest();
        $graph = $this->graph();
        self::assertContains($manifest->id, $graph->order);
        self::assertSame($manifest->package, $graph->packages[$manifest->id]);
    }

    public function test_namespace_boundary(): void
    {
        // The production compiler owns namespace and core-SPI exemptions.
        self::assertContains((new ($this->plugin()))->manifest()->id, $this->graph()->order);
    }

    public function test_config_cache_round_trip(): void
    {
        $directory = sys_get_temp_dir().'/chatom-contract-cache-'.bin2hex(random_bytes(8));
        $bootstrap = $this->app->bootstrapPath();
        $files = new Filesystem;
        $files->makeDirectory($directory.'/cache', 0755, true);
        $skeleton = dirname(new ReflectionClass(Application::class)->getFileName(), 3).'/laravel/bootstrap/app.php';
        $input = $this->app['config']->all();
        $files->put($directory.'/input.php', '<?php return '.var_export($input, true).';');
        $files->put($directory.'/app.php', '<?php $app = require '.var_export($skeleton, true).'; $app["config"]->set(require '.var_export($directory.'/input.php', true).'); return $app;');
        $this->app->useBootstrapPath($directory);
        $before = $this->app->make(RuntimeDefinitions::class)->plugins;

        try {
            $this->artisan('config:cache')->assertExitCode(0);
            Container::setInstance($this->app);
            Facade::setFacadeApplication($this->app);
            $config = require $this->app->getCachedConfigPath();
            self::assertIsArray($config);
            foreach ($before->sections as $section) {
                $key = (new $section)->key();
                self::assertEquals(Arr::get($input, $key), Arr::get($config, $key));
            }
            $this->app['config']->set($config);
            $this->artisan('chatom:optimize')->assertExitCode(0);
            $loader = $this->app->make(DefinitionsLoader::class);
            self::assertFileExists($loader->cache()->path());
            $after = $loader->load()->plugins;
            self::assertEquals($before, $after);
            self::assertContains((new ($this->plugin()))->manifest()->id, $after->order);
        } catch (AssertionFailedError $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            self::fail('Config cache round trip failed: '.$exception->getMessage());
        } finally {
            Container::setInstance($this->app);
            Facade::setFacadeApplication($this->app);
            $this->app->useBootstrapPath($bootstrap);
            $files->deleteDirectory($directory);
        }
    }

    /** The real space whose applicable components should be tested (forum overrides this). */
    protected function schemaSpaceId(): string
    {
        return 'default';
    }

    /** Consumer hook for additional assertions against a migrated schema. */
    protected function assertMigratedSchema(SchemaSpace $space): void {}

    public function test_schema_two_spaces_up_down_doctor_clean(): void
    {
        $baseline = $this->app->make(CompiledSchema::class);
        $source = $baseline->spaces[$this->schemaSpaceId()];
        $components = $baseline->applicable[$source->id];
        $spaces = [];

        foreach ([IdStrategy::Bigint, IdStrategy::Uuid7] as $strategy) {
            $id = 'contract_'.$strategy->value;
            $spaces[$id] = new SchemaSpace($id, false, $source->connection, $source->connectionPrefix, $strategy, 'ct_'.bin2hex(random_bytes(5)));
        }
        $compiled = new CompiledSchema($baseline->components, $spaces, array_fill_keys(array_keys($spaces), $components));
        $runner = new SchemaStepRunner($compiled, $this->app['db']);
        $doctor = new SchemaDoctor($compiled, $runner, new SchemaInspector, new SchemaComparator);
        $applied = [];

        try {
            foreach ($spaces as $space) {
                foreach ($compiled->plan($space->id) as $step) {
                    $runner->up($step->space, $step->component, $step->step);
                    $applied[] = $step;
                }
                $journal = array_map(static fn (PlannedStep $step): string => $step->migration, $compiled->plan($space->id));
                $this->assertMigratedSchema($space);
                $findings = $doctor->inspect($space->id, $journal);

                // SQLite cannot prove full definitions or distinguish an INTEGER PRIMARY KEY
                // from an explicit identity. PostgreSQL/MySQL must pass the full doctor.
                // SQLite still checks columns, keys, indexes, foreign keys and rollback.
                if ($runner->connection($space)->getDriverName() === 'sqlite') {
                    $findings = array_values(array_filter($findings, static fn (SchemaFinding $finding): bool => ! in_array($finding->kind, ['column-definition-unverified', 'index-definition-unverified', 'foreign-key-definition-unverified', 'column-auto-increment'], true)));
                }
                self::assertSame([], $findings, 'Schema doctor found drift for '.$space->id);
            }
        } finally {
            foreach (array_reverse($applied) as $step) {
                $runner->down($step->space, $step->component, $step->step);
            }
        }
        foreach ($spaces as $space) {
            foreach ($components as $component) {
                foreach ($compiled->components[$component]['tables'] as $table) {
                    self::assertFalse($runner->connection($space)->getSchemaBuilder()->hasTable($space->table($table)), 'Rollback left '.$table);
                }
            }
        }
    }
}
