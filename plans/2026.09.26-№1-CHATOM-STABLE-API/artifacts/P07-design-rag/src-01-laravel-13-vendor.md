# src-01 — laravel/framework v13.33.0 (vendor, composer install 2026-09-27): выдержки

- Инструмент: локальный `composer install` в scratch-worktree (PHP 8.3.33), `composer show laravel/framework` → `v13.33.0`; testbench `v11.3.0`.
- Назначение: первичный источник для E1/E3/E6 (`research/P07-design-rag.md`). Выдержки дословно, номера строк — файла v13.33.0.

## §1 `Migrations/Migrator.php` runMigration (432–451)
```php
    protected function runMigration($migration, $method, $name = null)
    {
        $connection = $this->resolveConnection(
            $migration->getConnection()
        );

        $callback = function () use ($connection, $migration, $method, $name) {
            if (method_exists($migration, $method)) {
                $this->fireMigrationEvent(new MigrationStarted($migration, $method, $name));

                $this->runMethod($connection, $migration, $method);

                $this->fireMigrationEvent(new MigrationEnded($migration, $method, $name));
            }
        };

        $this->getSchemaGrammar($connection)->supportsSchemaTransactions()
            && $migration->withinTransaction
                ? $connection->transaction($callback)
                : $callback();
```

## §2 `Migrations/Migrator.php` getMigrationFiles / getMigrationName (578–611)
```php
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

    /**
     * Require in all the migration files in a given path.
     *
     * @param  string[]  $files
     * @return void
     */
    public function requireFiles(array $files)
    {
        foreach ($files as $file) {
            $this->files->requireOnce($file);
        }
    }

    /**
     * Get the name of the migration.
     *
     * @param  string  $path
     * @return string
     */
    public function getMigrationName($path)
    {
        return str_replace('.php', '', basename($path));
    }
```

## §3 Schema transactions по грамматикам
```text
Schema/Grammars/Grammar.php:31:    protected $transactions = false;
Schema/Grammars/PostgresGrammar.php:18:    protected $transactions = true;
Schema/Grammars/SqlServerGrammar.php:16:    protected $transactions = true;
```
MySqlGrammar и SQLiteGrammar не переопределяют `$transactions = false` из `Grammar.php` → DDL-миграция на MySQL/SQLite **не** оборачивается в транзакцию.

## §4 enum по грамматикам
```text
Schema/Grammars/SQLiteGrammar.php:873:    protected function typeEnum(Fluent $column)
Schema/Grammars/SQLiteGrammar.php-874-    {
Schema/Grammars/SQLiteGrammar.php-875-        return sprintf(
Schema/Grammars/SQLiteGrammar.php-876-            'varchar check ("%s" in (%s))',
Schema/Grammars/SQLiteGrammar.php-877-            $column->name,
Schema/Grammars/MySqlGrammar.php:933:    protected function typeEnum(Fluent $column)
Schema/Grammars/MySqlGrammar.php-934-    {
Schema/Grammars/MySqlGrammar.php-935-        return sprintf('enum(%s)', $this->quoteString($column->allowed));
Schema/Grammars/MySqlGrammar.php-936-    }
Schema/Grammars/MySqlGrammar.php-937-
Schema/Grammars/PostgresGrammar.php:972:    protected function typeEnum(Fluent $column)
Schema/Grammars/PostgresGrammar.php-973-    {
Schema/Grammars/PostgresGrammar.php-974-        return sprintf(
Schema/Grammars/PostgresGrammar.php-975-            'varchar(255) check ("%s" in (%s))',
Schema/Grammars/PostgresGrammar.php-976-            $column->name,
```

## §5 `Schema/Blueprint.php`
```text
103:    public function __construct(Connection $connection, $table, ?Closure $callback = null)
1322:    public function timestamps($precision = null)
1349:    public function timestampsTz($precision = null)
1967:    public function getColumns()
1977:    public function getCommands()
2007:    public function getAddedColumns()
```
Метода `check()` в Blueprint нет.

## §6 Интроспекция колонок (PG `type_name` = `pg_type.typname`; MySQL `type_name` = `information_schema.columns.data_type`)
```php
    public function compileColumns($schema, $table)
    {
        $serverVersion = $this->connection->getServerVersion();

        return sprintf(
            'select a.attname as name, t.typname as type_name, format_type(a.atttypid, a.atttypmod) as type, '
            .(version_compare($serverVersion, '9.1', '<')
                ? 'null as collation, '
                : '(select tc.collcollate from pg_catalog.pg_collation tc where tc.oid = a.attcollation) as collation, ')
            .'not a.attnotnull as nullable, '
            .'(select pg_get_expr(adbin, adrelid) from pg_attrdef where c.oid = pg_attrdef.adrelid and pg_attrdef.adnum = a.attnum) as default, '
            .(version_compare($serverVersion, '12.0', '<') ? "'' as generated, " : 'a.attgenerated as generated, ')
            .'col_description(c.oid, a.attnum) as comment '
            .'from pg_attribute a, pg_class c, pg_type t, pg_namespace n '
            .'where c.relname = %s and n.nspname = %s and a.attnum > 0 and a.attrelid = c.oid and a.atttypid = t.oid and n.oid = c.relnamespace '
            .'order by a.attnum',
            $this->quoteString($table),
            $schema ? $this->quoteString($schema) : 'current_schema()'
        );
    }
    public function compileColumns($schema, $table)
    {
        return sprintf(
            'select column_name as `name`, data_type as `type_name`, column_type as `type`, '
            .'collation_name as `collation`, is_nullable as `nullable`, '
            .'column_default as `default`, column_comment as `comment`, '
            .'generation_expression as `expression`, extra as `extra` '
            .'from information_schema.columns where table_schema = %s and table_name = %s '
            .'order by ordinal_position asc',
            $schema ? $this->quoteString($schema) : 'schema()',
            $this->quoteString($table)
        );
    }
```
