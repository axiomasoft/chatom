<?php

declare(strict_types=1);

namespace Chatom\Testkit;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\Internal\Support\StoredValue;
use LogicException;

/** Applies the real baseline to an isolated, ad hoc test space. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class SchemaFixtures
{
    public function migrate(Space $space): void
    {
        [$compiled, $target] = $this->compile($space);
        $runner = new SchemaStepRunner($compiled, resolve('db'));
        $connection = resolve('db')->connection($target->connection);
        foreach ($compiled->plan($target->id) as $step) {
            $tables = $runner->createdBy($target, $step, $connection);

            if ($tables !== [] && $connection->getSchemaBuilder()->hasTable($tables[0])) {
                continue;
            }
            $runner->up($step->space, $step->component, $step->step);
        }
    }

    public function table(Space $space, string $entity): void
    {
        [$compiled, $target] = $this->compile($space);
        $runner = new SchemaStepRunner($compiled, resolve('db'));
        $connection = resolve('db')->connection($target->connection);

        if ($entity !== 'space_state' && ! $connection->getSchemaBuilder()->hasTable($target->table('space_state'))) {
            $first = $compiled->plan($target->id)[0];
            $runner->up($first->space, $first->component, $first->step);
        }
        foreach ($compiled->plan($target->id) as $step) {
            if (in_array($target->databaseTable($entity), $runner->createdBy($target, $step, $connection), true)) {
                $runner->up($step->space, $step->component, $step->step);

                return;
            }
        }

        throw new LogicException("No baseline step owns [{$entity}].");
    }

    public function rollback(Space $space): void
    {
        [$compiled, $target] = $this->compile($space);
        $runner = new SchemaStepRunner($compiled, resolve('db'));
        foreach (array_reverse($compiled->plan($target->id)) as $step) {
            $runner->down($step->space, $step->component, $step->step);
        }
    }

    /** @return array{CompiledSchema, SchemaSpace} */
    private function compile(Space $space): array
    {
        $database = resolve('db');
        $storage = resolve(StorageSettings::class);
        $space = $space->materialize($storage->tables, $storage->models, resolve(IdStrategySettings::class)->default->value, $database->getDefaultConnection());
        // The space transaction port fails closed on an undeclared connection (UnknownSpaceConnectionException).
        $connection = resolve(SpaceTransactions::class)->connection($space->spaceId());

        $name = $connection->getName();

        if ($name === null) {
            throw new LogicException('Schema fixtures require a named test connection.');
        }
        $configuration = $connection->getConfig();

        if (! is_array($configuration)) {
            throw new LogicException('Schema fixtures require a connection configuration.');
        }
        $configuration = StoredValue::map($configuration);

        if ($connection->getDriverName() === 'sqlite') {
            if ($connection->getConfig('database') !== ':memory:' && ! IsolatedSpaceDatabase::ownsSqlite($name)) {
                throw new LogicException('Schema fixtures require an owned SQLite test connection.');
            }
        } else {
            TestDatabaseGuard::assertSafeForDestructiveWork($configuration);
        }
        $prefix = $space->tablePrefixValue();
        $prefix ??= str_ends_with($space->table('channels'), '_channels') ? substr($space->table('channels'), 0, -9) : 'chatom';
        $target = new SchemaSpace($space->getId(), $space->getId() === 'default', $name, $connection->getTablePrefix(), IdStrategy::from($space->idStrategyKey()), $prefix, $space->tableOverrides());
        $baseline = resolve(CompiledSchema::class);
        $ids = $baseline->applicable[$target->id] ?? array_values(array_diff(array_keys($baseline->components), ['audit', 'forum']));
        $components = [];
        foreach ($ids as $id) {
            $components[] = new class($id, $baseline->components[$id]) implements SchemaComponent
            {
                /** @param array{tables: list<string>, depends_on: list<string>, steps: array<string, class-string<SchemaStep>>, retired?: array<string, string>} $definition */
                public function __construct(private string $name, private array $definition) {}

                public function id(): string
                {
                    return $this->name;
                }

                public function tables(): array
                {
                    return $this->definition['tables'];
                }

                public function steps(): array
                {
                    return $this->definition['steps'];
                }

                public function dependsOn(): array
                {
                    return $this->definition['depends_on'];
                }

                public function appliesTo(SchemaSpace $space): bool
                {
                    return true;
                }
            };
        }
        $compiled = (new SchemaCompiler)->compile($components, [$target], [$target->connection => ConnectionIdentity::of($target->connection, $configuration)]);

        app()->instance(CompiledSchema::class, new CompiledSchema(
            $baseline->components,
            [...$baseline->spaces, $target->id => $target],
            [...$baseline->applicable, $target->id => $compiled->applicable[$target->id]],
        ));

        return [$compiled, $target];
    }
}
