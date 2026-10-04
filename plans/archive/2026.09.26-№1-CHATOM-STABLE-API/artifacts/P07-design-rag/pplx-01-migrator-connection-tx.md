# pplx-01 — Laravel migrator: соединение миграции, транзакция DDL, журнал, порядок файлов

- Инструмент: perplexity-web `search`, 2026-09-27 (дизайн P07).
- Запрос: «Laravel 12 and 13 migrator: when a migration class sets protected $connection, does Migrator run the migration's DDL on that connection and wrap it in a transaction (withinTransaction, supportsSchemaTransactions)? Which grammars support schema transactions (PostgreSQL, SQLite, MySQL)? Is the migrations journal table written on the default/--database connection rather than the migration's connection? How are migration files from several loadMigrationsFrom paths ordered?»
- Источники ответа: laravel.com/docs/12.x/migrations, api.laravel.com (без прямой проверки исходника — оговорено в самом ответе).

## Ответ (дословно, сокращены только пустые строки)

Да: миграция с protected $connection = '…' исполняется через указанное соединение, и именно его schema grammar определяет, будет ли up()/down() обёрнут в транзакцию. Но стандартный журнал миграций (migrations) остаётся на соединении мигратора — обычно это default connection или соединение, выбранное через --database, — а не автоматически переносится вслед за $connection миграционного класса.

В документации Laravel 12 $connection описан как соединение, которое должна использовать миграция. В миграторе проверяются и грамматика соединения самой миграции, и флаг $withinTransaction миграции: транзакция запускается, только если grammar поддерживает транзакции и флаг включён. […] Laravel 13 указывает поддержку в PostgresGrammar; базовое значение — false, а MySQL и SQLite его не переопределяют. Эта проверка управляет транзакцией вокруг метода миграции в целом, а не только отдельными DDL-командами.

Выбор $connection миграции не меняет соединение репозитория миграций. Поэтому строки об успешно выполненных миграциях записываются в таблицу migrations через соединение, назначенное самому мигратору […]. Практическое следствие: DDL может пойти в одно соединение, а журнал — в другое.

Laravel собирает файлы из всех переданных путей, затем сортирует общий набор по имени миграции — то есть по имени файла без пути. […] При одинаковых именах миграций возникает коллизия, поскольку имя используется как ключ; не полагайтесь на порядок путей для разрешения таких дубликатов.

## Проверка первичным источником

Подтверждено `src-01` §1–§3 (v13.33.0) и `http-01` (12.x): `runMigration()` берёт `$migration->getConnection()`, транзакция — только при `supportsSchemaTransactions() && withinTransaction`; `$transactions = true` только у Postgres/SqlServer; `getMigrationFiles()` — `keyBy(basename)` + `sortBy(name)` (дубликат имени молча перезаписывается); `repository->log()` — после `runMigration()`, на соединении репозитория.
