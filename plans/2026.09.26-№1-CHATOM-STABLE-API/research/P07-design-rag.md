# P07 design — синтез внешнего ресерча (2026-09-27)

Captures: `artifacts/P07-design-rag/` (индекс — `README.md`). Ответ поисковика — провенанс; вывод, меняющий контракт, подтверждён
первичным источником (исходники laravel/framework 12.x через raw GitHub и v13.33.0 из vendor; официальные руководства MySQL 8.4 и PostgreSQL 18)
или прогоном дизайнера (`artifacts/P07-design/facts/{schema-worked-example.out,harness.out}`). Версии перепроверяются исполнителем
(`composer show laravel/framework`).

Решения P07, зависящие от внешних фактов: (1) где исполняется DDL миграции и где пишется журнал; (2) транзакционность DDL по драйверам;
(3) лимиты длины идентификаторов и их пространства имён; (4) именованные CHECK: поддержка по драйверам и в Blueprint; (5) лимит длины ключа
индекса MySQL; (6) TIMESTAMP vs DATETIME на MySQL; (7) интроспекция колонок/типов и доступные типы Blueprint (tsvector, gin);
(8) публикация миграций пакета. Остальное — факты репозитория (`RAG:—`, `research/P07-design.md §3`) и внутренние решения (D16, D19, D23, D25, D31,
D-P03-*, D-P04-*, D-P05-*, D-P06-*).

| # | Вопрос | Вывод | Статус | Влияние на контракт |
|:--|:--|:--|:--|:--|
| E1 | На каком соединении миграция исполняет DDL и где журнал? | DDL — на `$migration->getConnection()`; журнал `migrations` — на соединении репозитория мигратора (default/`--database`), запись **после** `runMigration()` | RAG:✅ pplx-01 + `http-01` + `src-01` §1 | `StepMigration::getConnection()` = соединение space; журнал остаётся единственной истиной исполнения (D25). Крах между коммитом DDL и записью журнала → «объект есть, журнала нет» → `SchemaStateException::objectsExist` + `chatom:schema:repair --step` (никакой авто-починки) |
| E2 | Какие драйверы оборачивают миграцию в транзакцию? | Только PostgreSQL (и SQL Server): `$transactions = true`; MySQL/SQLite — нет. Обёртка — вокруг всего `up()` при `withinTransaction` | RAG:✅ pplx-01 + `src-01` §1, §3 | PG: шаг атомарен целиком. MySQL/SQLite: «один шаг = одна таблица с её индексами/FK/CHECK» ограничивает частичный сбой одной таблицей; повтор → `objectsExist` → doctor/repair. Каталог baseline — строго одна таблица на шаг |
| E3 | Лимиты идентификаторов | PG: 63 **байта** (усечение с NOTICE — два длинных имени сливаются); имена индексов уникальны в схеме среди всех отношений; MySQL: 64 символа на таблицы/индексы/constraints, CHECK — уникальны в схеме; SQLite — без отдельного лимита | RAG:✅ pplx-02 + `http-05`, `http-06` | `SchemaNames::identifier()`: `{таблица-с-connection-prefix}_{suffix}`, >63 байт → 54 байта + `_` + 8 hex sha256 (детерминированно, ≤63). Имя включает физическую таблицу → уникально на схему для разных spaces; таблица >63 — ошибка компиляции |
| E4 | Именованные CHECK | Laravel 12/13 Blueprint **не имеет** `check()`; `enum()` компилируется в PG `varchar(255) check (…)` с автоименем, SQLite `varchar check`, MySQL — нативный `ENUM`. MySQL ≥ 8.0.16 исполняет `ALTER TABLE … ADD CONSTRAINT … CHECK`, но **запрещает CHECK на колонках, участвующих в referential action FK**. SQLite не умеет `ADD CONSTRAINT` | RAG:✅ pplx-03 + `http-02`, `http-06`, `src-01` §4–§5 | `SpaceSchema::check()/checkIn()` = `alter table … add constraint <name> check (…)` на PG/MySQL; SQLite пропускает (dev-only, D19). **F-P07-06**: CHECK `parent_id <> id` на MySQL невозможен (parent_id имеет `ON DELETE SET NULL`) — только PG. DB `enum` не используется нигде |
| E5 | Длина ключа индекса MySQL | InnoDB DYNAMIC: 3072 байта на весь ключ; utf8mb4 = 4 байта/символ; `varchar(255)` = до 1020 байт | RAG:✅ pplx-04 + `http-04` | **F-P07-05**: `receipts` unique из 6 × `varchar(255)` (до 6120 байт) на MySQL не создаётся. Baseline: `actor_type(32)+actor_id(64)+operation(64)+target_key(255)+client_key(255)` = 2680 байт; каждый unique каталога ≤ 3072 (проверено §3.3) |
| E6 | TIMESTAMP vs DATETIME на MySQL | TIMESTAMP: 1970…2038-01-19 UTC + конверсия через time zone сессии; DATETIME: до 9999, без конверсии | RAG:✅ pplx-04 + `http-03` | Все моменты времени — `dateTime` (`SpaceSchema::time()`, `timestamps()`); PG/SQLite без изменений (`timestamp`), MySQL — `datetime`. `Blueprint::timestamps()` (= `timestamp`) в шагах не используется |
| E7 | Интроспекция и типы | PG `type_name` = `pg_type.typname` (`uuid`, `bpchar`, `int8`, `timestamp`, `bool`, `float8`, `tsvector`); MySQL = `data_type` (`char`, `bigint`, `datetime`, `tinyint`…); `getForeignKeys()` на SQLite не отдаёт имён; Blueprint 12/13 имеет `tsvector()` и `index(…, $algorithm)` | RAG:✅ `src-01` §6, `http-07`; SQLite — прогон `harness.out` | `TypeMap` (Blueprint-тип → `type_name` по драйверу); FK сравниваются по имени (PG/MySQL) и по сигнатуре (SQLite); PG-строки `TypeMap` — **VERIFY-AT-EXEC** (P07.6 CI) с предписанной реакцией. forum `search_vector` — `tsvector()->storedAs()` + GIN-индекс через Blueprint |
| E8 | Публикация миграций пакета | `publishesMigrations` при публикации **переписывает дату** в имени файла | RAG:✅ ctx7-01 (вывод из `http-01`: ключ = basename) | Опубликованная копия тонкой миграции получила бы другое имя и исполнилась бы повторно → пакеты chatom миграции **не публикуют** (D-P07-09); файлы default space грузятся `loadMigrationsFrom` |

Отклонено/уточнено:
- Каркас «отпечаток в имени миграции» — отклонено (D-P07-12): изменение отпечатка давало бы новые имена → повторное создание таблиц. Отпечаток —
  строка `space_state` в самой базе space; журнал исполнения остаётся один (D25).
- Каркас «CHECK везде одинаково» — уточнено E4: SQLite без CHECK (dev-only), MySQL без CHECK на колонках с FK-действием.
- Каркас «статические файлы для forum-space» — отклонено (D-P07-11): id forum-space настраивается; файлы всех не-default spaces пишет
  `chatom:schema:sync`.
- Ответ pplx-01 без построчной проверки исходника (оговорено самим ответом) — закрыт `http-01` и `src-01`.


## Design remediation 2026-09-27

DA-01–05: новые внешние утверждения не добавлены. Проверка по локальному vendor, реальным design code и собственным Docker-контейнерам; provenance, версии, команды и границы — `artifacts/design-remediation-2026-09-27/README.md`. Исторические captures сохраняются.
