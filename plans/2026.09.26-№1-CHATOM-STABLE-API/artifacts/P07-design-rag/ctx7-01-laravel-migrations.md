# ctx7-01 — Laravel 13 docs: соединение миграции, публикация миграций пакета

- Инструмент: context7 `query-docs`, libraryId `/laravel/docs`, 2026-09-27 (дизайн P07).
- Запрос: «Migration $connection property and $withinTransaction; package service provider loadMigrationsFrom; migrate --path; Schema::getColumns getIndexes getForeignKeys inspection»

## Ответ (дословно, выдержки)

### Set migration database connection with $connection property
Source: https://github.com/laravel/docs/blob/13.x/migrations.md
«Specify a specific database connection for the migration when interacting with a database other than the application's default connection.»
```php
protected $connection = 'pgsql';
```

### Inspect schema on a specific connection
Source: https://github.com/laravel/docs/blob/13.x/database.md
```php
$columns = Schema::connection('sqlite')->getColumns('users');
```

### Publish package database migrations with publishesMigrations
Source: https://github.com/laravel/docs/blob/13.x/packages.md
«Use publishesMigrations in the boot method to register package migration files for publishing. Laravel automatically updates the timestamp prefix in the filenames to reflect the current date and time upon publishing.»

## Вывод для P07

Публикация миграций переименовывает файл (новая дата) → опубликованная копия тонкой миграции получает **другое имя** и исполнилась бы второй раз рядом с `loadMigrationsFrom` пакета. Детерминированные имена D25 несовместимы с публикацией миграций → пакеты chatom миграции **не публикуют** (D-P07-09). Подтверждение исходником не требуется: вывод следует из `getMigrationFiles()` (`http-01`: ключ = basename).
