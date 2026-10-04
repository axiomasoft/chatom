# http-01…07 — первичные источники (WebFetch, 2026-09-27, дизайн P07)

Каждая секция — URL, дата, выдержка дословно (как вернул fetch). Провенанс для `research/P07-design-rag.md` E1–E6.

## http-01 — laravel/framework 12.x `Migrations/Migrator.php`

URL: https://raw.githubusercontent.com/laravel/framework/12.x/src/Illuminate/Database/Migrations/Migrator.php

```php
protected function runMigration($migration, $method)
{
    $connection = $this->resolveConnection(
        $migration->getConnection()
    );

    $callback = function () use ($connection, $migration, $method) {
        if (method_exists($migration, $method)) {
            $this->fireMigrationEvent(new MigrationStarted($migration, $method));

            $this->runMethod($connection, $migration, $method);

            $this->fireMigrationEvent(new MigrationEnded($migration, $method));
        }
    };

    $this->getSchemaGrammar($connection)->supportsSchemaTransactions()
        && $migration->withinTransaction
            ? $connection->transaction($callback)
            : $callback();
}

public function getMigrationFiles($paths)
{
    return (new Collection($paths))
        ->flatMap(fn ($path) => str_ends_with($path, '.php') ? [$path] : $this->files->glob($path.'/*_*.php'))
        ->filter()
        ->values()
        ->keyBy(fn ($file) => $this->getMigrationName($file))
        ->sortBy(fn ($file, $key) => $key)
        ->all();
}
```
runUp: «Once we have run a migrations class, we will log that it was run in this repository» → `$this->repository->log($name, $batch);`
Репозиторий использует соединение из `setSource($name)` (вызывается в `setConnection()`), не соединение миграции.
Отличие от 13.x (`src-01` §1): в 13.x `runMigration($migration, $method, $name = null)` передаёт `$name` в события — семантика та же.

## http-02 — laravel/framework 12.x `Schema/Blueprint.php`

URL: https://raw.githubusercontent.com/laravel/framework/12.x/src/Illuminate/Database/Schema/Blueprint.php

- Конструктор: `public function __construct(Connection $connection, $table, ?Closure $callback = null)` (как 13.x — `src-01` §5).
- Публичные: `getColumns()`, `getCommands()`, `getAddedColumns()`, `getTable()`.
- Метода `check()` нет.
- `timestamps($precision = null)` → `timestamp('created_at', $precision)->nullable()`, `timestamp('updated_at', …)->nullable()`.
- `foreignId($column)`.

## http-03 — MySQL 8.4 «The DATE, DATETIME, and TIMESTAMP Types»

URL: https://dev.mysql.com/doc/refman/8.4/en/datetime.html

> «The supported range is '1000-01-01 00:00:00' to '9999-12-31 23:59:59'.» (DATETIME)
> «TIMESTAMP has a range of '1970-01-01 00:00:01' UTC to '2038-01-19 03:14:07' UTC.»
> «MySQL converts TIMESTAMP values from the current time zone to UTC for storage, and back from UTC to the current time zone for retrieval. (This does not occur for other types such as DATETIME.)»

## http-04 — MySQL 8.4 «Limits on InnoDB Tables»

URL: https://dev.mysql.com/doc/refman/8.4/en/innodb-limits.html

> «The index key prefix length limit is 3072 bytes for InnoDB tables that use DYNAMIC or COMPRESSED row format.»
> «The limits that apply to index key prefixes also apply to full-column index keys.»
> «A maximum of 16 columns is permitted for multicolumn indexes.»
> «the maximum index key length is 1536 bytes when the page size is 8KB, and 768 bytes when the page size is 4KB.»

## http-05 — PostgreSQL 18 «Lexical Structure» §4.1.1

URL: https://www.postgresql.org/docs/current/sql-syntax-lexical.html

> «The system uses no more than NAMEDATALEN-1 bytes of an identifier; longer names can be written in commands, but they will be truncated. By default, NAMEDATALEN is 64 so the maximum identifier length is 63 bytes.»

## http-06 — MySQL 8.4 «CHECK Constraints»

URL: https://dev.mysql.com/doc/refman/8.4/en/create-table-check-constraints.html

> «In MySQL, each constraint type has its own namespace per schema (database). Consequently, CHECK constraint names must be unique per schema; no two tables in the same schema can share a CHECK constraint name.»
> «Foreign key referential actions (ON UPDATE, ON DELETE) are prohibited on columns used in CHECK constraints. Likewise, CHECK constraints are prohibited on columns used in foreign key referential actions.»
> Синтаксис: `[CONSTRAINT [symbol]] CHECK (expr) [[NOT] ENFORCED]`.
Выдержка страницы 8.4 не содержит истории «8.0.16» (fetch это отметил); D19 требует ≥ 8.4 — вопрос версии не влияет.

## http-07 — laravel/framework 12.x `Schema/Blueprint.php`: tsvector, index algorithm

URL: https://raw.githubusercontent.com/laravel/framework/12.x/src/Illuminate/Database/Schema/Blueprint.php

```php
public function tsvector($column)
{
    return $this->addColumn('tsvector', $column);
}
```
`public function index($columns, $name = null, $algorithm = null)` — 13.33 то же (`src-01`, `PostgresGrammar::typeTsvector`, `modifyStoredAs`).
Вывод: forum `search_vector` (PG) выражается Blueprint-ом (`tsvector()->storedAs(...)` + `index(..., 'gin')`), без сырого `ALTER TABLE`.
