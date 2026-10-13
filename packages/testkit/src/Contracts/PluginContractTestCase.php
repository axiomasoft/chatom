<?php

declare(strict_types=1);

namespace Chatom\Testkit\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Configuration\Contracts\ConfigSection;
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
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Facade;
use Illuminate\Testing\PendingCommand;
use Orchestra\Testbench\Foundation\Application;
use PHPUnit\Exception;
use ReflectionClass;
use Throwable;

/** Reusable integration checks; providers and the plugin class belong to the consumer. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class PluginContractTestCase extends PackageTestCase
{
    /** @return class-string<Plugin> */
    abstract protected function plugin(): string;

    protected function graph(): CompiledPluginGraph
    {
        try {
            return (new PluginGraphCompiler)->compile(array_values(array_unique([...Plugins::registered($this->application()), $this->plugin()])));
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
        self::assertSame($manifest->resourceRoot, $graph->resourceRoot($manifest->id));
    }

    public function test_namespace_boundary(): void
    {
        // The production compiler owns namespace and core-SPI exemptions.
        self::assertContains((new ($this->plugin()))->manifest()->id, $this->graph()->order);
    }

    public function test_config_cache_round_trip(): void
    {
        $directory = sys_get_temp_dir().'/chatom-contract-cache-'.bin2hex(random_bytes(8));
        $bootstrap = $this->application()->bootstrapPath();
        $files = new Filesystem;
        $files->makeDirectory($directory.'/cache', 0755, true);
        $source = new ReflectionClass(Application::class)->getFileName();
        self::assertIsString($source);
        $skeleton = dirname($source, 3).'/laravel/bootstrap/app.php';
        $input = $this->application()->make(Repository::class)->all();
        $files->put($directory.'/input.php', '<?php return '.var_export($input, true).';');
        $files->put($directory.'/app.php', '<?php $app = require '.var_export($skeleton, true).'; $app["config"]->set(require '.var_export($directory.'/input.php', true).'); return $app;');
        $this->application()->useBootstrapPath($directory);
        $before = $this->application()->make(RuntimeDefinitions::class)->plugins;

        try {
            $pending = $this->artisan('config:cache');
            self::assertInstanceOf(PendingCommand::class, $pending);
            self::assertSame(0, $pending->run());
            Container::setInstance($this->application());
            Facade::setFacadeApplication($this->application());
            $config = require $this->application()->getCachedConfigPath();
            self::assertIsArray($config);
            foreach ($before->sections as $section) {
                $instance = new $section;
                self::assertInstanceOf(ConfigSection::class, $instance);
                $key = $instance->key();
                self::assertEquals(Arr::get($input, $key), Arr::get($config, $key));
            }
            $this->application()->make(Repository::class)->set($config);
            $pending = $this->artisan('chatom:optimize');
            self::assertInstanceOf(PendingCommand::class, $pending);
            self::assertSame(0, $pending->run());
            $loader = $this->application()->make(DefinitionsLoader::class);
            self::assertFileExists($loader->cache()->path());
            $after = $loader->load()->plugins;
            self::assertEquals($before, $after);
            self::assertContains((new ($this->plugin()))->manifest()->id, $after->order);
        } catch (Throwable $exception) {
            if ($exception instanceof Exception) {
                throw $exception;
            }
            self::fail('Config cache round trip failed: '.$exception->getMessage());
        } finally {
            Container::setInstance($this->application());
            Facade::setFacadeApplication($this->application());
            $this->application()->useBootstrapPath($bootstrap);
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
        $baseline = $this->application()->make(CompiledSchema::class);
        $source = $baseline->spaces[$this->schemaSpaceId()];
        $components = $baseline->applicable[$source->id];
        $spaces = [];

        foreach ([IdStrategy::Bigint, IdStrategy::Uuid7] as $strategy) {
            $id = 'contract_'.$strategy->value;
            $spaces[$id] = new SchemaSpace($id, false, $source->connection, $source->connectionPrefix, $strategy, 'ct_'.bin2hex(random_bytes(5)));
        }
        $compiled = new CompiledSchema($baseline->components, $spaces, array_fill_keys(array_keys($spaces), $components));
        $runner = new SchemaStepRunner($compiled, $this->application()->make(DatabaseManager::class));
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
