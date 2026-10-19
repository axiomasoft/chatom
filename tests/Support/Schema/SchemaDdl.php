<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Schema;

use Chatom\Attachments\Internal\Schema\AttachmentsSchemaComponent;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Poll\Internal\Schema\PollSchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Components\AuditSchemaComponent;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Components\RegistrySchemaComponent;
use Chatom\Schema\Internal\Contracts\SchemaWriter;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaObject;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\LiveSchemaWriter;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Schema\Internal\Services\SchemaInspector;
use Chatom\Schema\Internal\Services\SpaceSchemaFactory;
use Chatom\Webhooks\Internal\Schema\WebhooksSchemaComponent;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

final class SchemaDdl
{
    /**
     * The frozen baseline graph; the registry component came after the baseline DDL was accepted, so it joins on request.
     *
     * @param  list<SchemaSpace>  $spaces
     */
    public static function compile(array $spaces, bool $withRegistry = false): CompiledSchema
    {
        $identities = [];
        foreach ($spaces as $space) {
            $identities[$space->connection] = ConnectionIdentity::of($space->connection, config('database.connections.'.$space->connection));
        }

        return (new SchemaCompiler)->compile([
            new CoreSchemaComponent, new AuditSchemaComponent, new AttachmentsSchemaComponent,
            new WebhooksSchemaComponent, new PollSchemaComponent, new ForumSchemaComponent('forum'),
            ...($withRegistry ? [new RegistrySchemaComponent] : []),
        ], $spaces, $identities);
    }

    public static function pretend(string $driver, bool $baselineOnly = true): string
    {
        $name = 'baseline_'.$driver;
        config()->set('database.connections.'.$name, [
            'driver' => $driver, 'host' => 'unreachable.invalid', 'database' => ':memory:',
            'prefix' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            'version' => '8.4.0', 'search_path' => 'public',
        ]);
        $compiled = self::compile([
            new SchemaSpace('default', true, $name, '', IdStrategy::Uuid7, 'chatom'),
            new SchemaSpace('forum', false, $name, '', IdStrategy::Uuid7, 'chatom_forum'),
            new SchemaSpace('crm', false, $name, '', IdStrategy::Bigint, 'crm_chat'),
        ]);
        $connection = DB::connection($name);
        $writer = new class(new LiveSchemaWriter($connection)) implements SchemaWriter
        {
            public function __construct(private LiveSchemaWriter $live) {}

            public function connection(): Connection
            {
                return $this->live->connection();
            }

            public function create(string $table, Closure $define): void
            {
                $this->live->create($table, $define);
            }

            public function alter(string $table, Closure $define): void
            {
                $this->live->alter($table, $define);
            }

            public function drop(string $table): void
            {
                $this->live->drop($table);
            }

            public function createObject(SchemaObject $object): void
            {
                $this->live->createObject($object);
            }

            public function dropObject(SchemaObject $object): void
            {
                $this->live->dropObject($object);
            }

            public function backfill(Closure $work): void {}
        };
        $queries = $connection->pretend(static function () use ($compiled, $writer, $baselineOnly): void {
            foreach ($compiled->plan() as $step) {
                if ($baselineOnly && ! str_contains($step->class, '\\V1\\')) {
                    continue;
                }

                (new $step->class)->up(SpaceSchemaFactory::make(
                    $compiled->space($step->space), $step->component,
                    $compiled->components[$step->component]['tables'], $compiled->referenceable($step->component), $writer,
                ));
            }
        });

        return implode("\n", array_map(static fn (array $query): string => rtrim($query['query'], ';').';', $queries))."\n";
    }

    /** @return array<string, list<string>> */
    public static function dump(Connection $connection): array
    {
        $builder = $connection->getSchemaBuilder();
        $prefix = $connection->getTablePrefix();
        $result = [];
        foreach ((new SchemaInspector)->tables($connection) as $table) {
            $local = str_starts_with($table, $prefix) ? substr($table, strlen($prefix)) : $table;

            if ($local === 'migrations' || $local === 'sqlite_sequence') {
                continue;
            }
            $lines = [];
            foreach ($builder->getColumns($local) as $column) {
                $lines[] = '  C '.$column['name'].':'.$column['type'].($column['nullable'] ? '?' : '').($column['default'] !== null ? '='.$column['default'] : '').($column['auto_increment'] ? ' ai' : '');
            }
            $indexes = $builder->getIndexes($local);
            usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
            foreach ($indexes as $index) {
                $lines[] = '  I '.($index['primary'] ? '(primary)' : $index['name']).' ('.implode(',', $index['columns']).')'.($index['unique'] && ! $index['primary'] ? ' unique' : '');
            }
            foreach ($builder->getForeignKeys($local) as $foreign) {
                $lines[] = '  F ('.implode(',', $foreign['columns']).') -> '.$foreign['foreign_table'].'('.implode(',', $foreign['foreign_columns']).') '.$foreign['on_delete'];
            }
            $result[$table] = $lines;
        }
        ksort($result);

        return $result;
    }
}
