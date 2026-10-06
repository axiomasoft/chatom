<?php

declare(strict_types=1);

namespace Chatom\Tests\Performance\QueryPlan;

use Chatom\Configuration\Data\StorageSettings;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Schema\Internal\Services\SchemaNames;
use Chatom\Testkit\Internal\Services\QueryProbe;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Loads `tests/Performance/QueryPlan/catalog.php` and resolves physical table and index names through the schema naming API. */
final class PlanCatalog
{
    /** @return list<array<string, mixed>> */
    public static function rows(): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = require __DIR__.'/catalog.php';

        return $rows;
    }

    /** Rows with an owner that PostgreSQL must serve through the named index (everything not `pending`). @return list<array<string, mixed>> */
    public static function servedRows(): array
    {
        return array_values(array_filter(self::rows(), static fn (array $row): bool => ! isset($row['pending'])));
    }

    /** @return list<array<string, mixed>> */
    public static function mysqlRows(): array
    {
        return array_values(array_filter(
            self::servedRows(),
            static fn (array $row): bool => $row['mysql'] === 'natural',
        ));
    }

    /** Dataset names for Pest: `row [index]` => arguments. @param list<array<string, mixed>> $rows @return array<string, array{0: array<string, mixed>}> */
    public static function named(array $rows): array
    {
        $named = [];

        foreach ($rows as $row) {
            $named[$row['row'].' ['.$row['index'].']'] = [$row];
        }

        return $named;
    }

    public static function physicalTable(string $logical): string
    {
        return match ($logical) {
            'topics' => (new ForumTopic)->getTable(),
            'search_document' => (new ForumSearchDocument)->getTable(),
            default => app(StorageSettings::class)->table($logical),
        };
    }

    public static function physicalIndex(array $row): string
    {
        return SchemaNames::identifier(self::physicalTable((string) $row['table']), (string) $row['index']);
    }

    /** @return list<string> every physical table the catalog touches */
    public static function tables(): array
    {
        return array_values(array_unique(array_map(static fn (array $row): string => self::physicalTable((string) $row['table']), self::rows())));
    }

    /** The first captured SELECT that reads the row's table: owners run schema probes and eager loads around it. @return array{sql: string, bindings: list<mixed>} */
    public static function select(array $row, mixed $dataset): array
    {
        $table = self::physicalTable((string) $row['table']);

        if (isset($row['seed'])) {
            ($row['seed'])($dataset);
        }

        $trace = QueryProbe::capture(fn () => ($row['probe'])($dataset));

        foreach ($trace->selects() as $select) {
            if (str_contains($select['sql'], '"'.$table.'"') || str_contains($select['sql'], '`'.$table.'`')) {
                return ['sql' => $select['sql'], 'bindings' => $select['bindings']];
            }
        }

        throw new RuntimeException("The owner probe of [{$row['row']}] never selected from [{$table}].");
    }

    /** Runs an owner that writes (claims, marks) inside a transaction that is always rolled back. */
    public static function rolledBack(Closure $owner): mixed
    {
        DB::beginTransaction();

        try {
            return $owner();
        } finally {
            DB::rollBack();
        }
    }

    public static function driver(): string
    {
        return getenv('DB_CONNECTION') ?: 'sqlite';
    }
}
