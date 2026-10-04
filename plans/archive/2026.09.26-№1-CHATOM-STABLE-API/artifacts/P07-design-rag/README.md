# P07 design — retrieval captures (2026-09-27)

Сырые ответы внешних инструментов при дизайне P07. **Провенанс, не норматив и не самопроверка.** Синтез — `research/P07-design-rag.md`.
Переиспользованы (не устарели): `artifacts/research-rag/` R-05/R-06 (`research/01-external-research.md`), P06 `http-01` (транзакции Laravel),
`pplx-15-db-versions.md` (D19).

| Файл | Инструмент | Запрос (кратко) | Использовано в |
|:--|:--|:--|:--|
| `pplx-01-migrator-connection-tx.md` | perplexity search | соединение миграции, транзакция DDL, журнал, порядок файлов | E1, E2 |
| `pplx-02-identifier-limits.md` | perplexity search | лимиты идентификаторов PG/MySQL/SQLite, уникальность имён индексов | E3 |
| `pplx-03-check-constraints.md` | perplexity search | CHECK в MySQL 8.4/SQLite, `check()` в Blueprint, enum по грамматикам | E4 |
| `pplx-04-mysql-key-length-timestamp.md` | perplexity search | MySQL 3072-байтный ключ индекса; TIMESTAMP 2038 vs DATETIME | E5, E6 |
| `http-01-07-primary-sources.md` | WebFetch | laravel/framework 12.x Migrator/Blueprint; MySQL 8.4 datetime, innodb-limits, CHECK; PG 18 lexical | E1–E7 |
| `ctx7-01-laravel-migrations.md` | context7 `/laravel/docs` | `$connection` миграции, `publishesMigrations` переименовывает файлы | E8 |
| `src-01-laravel-13-vendor.md` | локальный vendor laravel/framework v13.33.0 | runMigration, getMigrationFiles, `$transactions`, typeEnum, Blueprint, compileColumns | E1, E2, E4, E7 |
