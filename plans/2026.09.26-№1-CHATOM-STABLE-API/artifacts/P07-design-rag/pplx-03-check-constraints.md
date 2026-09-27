# pplx-03 — CHECK constraints: MySQL 8.4, SQLite, Laravel Blueprint

- Инструмент: perplexity-web `search`, 2026-09-27 (дизайн P07).
- Запрос: «MySQL 8.4 CHECK constraints enforced since 8.0.16 ALTER TABLE ADD CONSTRAINT name CHECK; SQLite cannot ADD CONSTRAINT via ALTER TABLE; does Laravel 12 or 13 schema Blueprint have a check() constraint method; Laravel enum column on PostgreSQL and SQLite compiled as varchar with check constraint while MySQL uses native ENUM»
- Источники ответа: github.com/ditscheri/laravel-check-constraints (+ api.laravel.com без ссылки).

## Ответ (дословно, сокращены только пустые строки)

Mostly yes, with one important distinction: Laravel 12 and 13 do not expose a built-in $table->check(...) method on Blueprint; $table->enum(...) is a separate column abstraction whose SQL depends on the database grammar.

The official Laravel 12 and 13 Blueprint API lists the built-in schema methods and includes enum(), but not check(). Blueprint is macroable, so a package or your own macro can add $table->check(...), but that is not a core Blueprint method in those versions. For an existing table, you can use database-specific SQL in a migration. For SQLite, adding a check to an existing table generally means rebuilding the table, rather than issuing ALTER TABLE ... ADD CONSTRAINT. For new tables, SQLite supports checks as part of CREATE TABLE.

Laravel’s documentation describes enum() as an ENUM-equivalent column with specified valid values, while the database grammar determines the concrete SQL representation. […] SQLite’s table-alteration limitations make a cross-database Schema::table(..., fn (Blueprint $table) => $table->check(...)) approach unsuitable without a package or driver-specific migration logic.

Your MySQL point is right: MySQL enforces CHECK constraints from 8.0.16 onward, so ALTER TABLE ... ADD CONSTRAINT name CHECK (...) is viable there. It doesn’t solve the portability gap with SQLite […].

## Проверка первичным источником

- Blueprint без `check()`: `src-01` §5 (13.33) и `http-02` (12.x) — подтверждено.
- enum: `src-01` §4 — PG `varchar(255) check (...)` (автоимя), SQLite `varchar check (...)`, MySQL — нативный `enum(...)`. Подтверждено.
- MySQL: `http-06` — «CHECK constraint names must be unique per schema»; «CHECK constraints are prohibited on columns used in foreign key referential actions». Версия 8.0.16 в выдержке страницы 8.4 отсутствует — MySQL 8.4/9.7 (D19) заведомо ≥ 8.0.16; синтаксис `[CONSTRAINT [symbol]] CHECK (expr) [[NOT] ENFORCED]` — `http-06`.
