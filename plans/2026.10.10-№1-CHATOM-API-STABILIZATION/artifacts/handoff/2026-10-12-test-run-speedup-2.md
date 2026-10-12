# Handoff 2026-10-12 (часть 2) — оставшиеся медленные тесты

Промпт для новой сессии Claude Code в `/home/vostrikov/projects/packages/chatom`. Первая часть: `2026-10-12-test-run-speedup.md`
(окружение и ограничения оттуда остаются в силе: `php8.4` в PATH, docker через `sg docker -c`, песочница выключена, логи внутри
репо, не `pkill -f`, чужие контейнеры `chatom-bench-*`/`azguard-*` не трогать).

## Что уже сделано (в коммитах)

- `scripts/t [sqlite|mysql|pgsql|all] [--keep|--stop|--changed|-j N|-p пакет] [pest args]` — единый вход; описание в `CONTRIBUTING.md`.
  `all` гонит три движка одновременно, по 8 воркеров. `--keep` держит контейнеры `chatom-keep-<engine>`.
- `DB_KEEP`, `TEST_DB_DIR` в `scripts/db-test-env.sh` и `scripts/test-db.sh`.
- Группа `database-free` (`tests/TestCase.php`): файл с `pest()->group('database-free')` не пересоздаёт схему перед каждым тестом.
- Баг параллели: `getTableListing()` на MySQL видит таблицы всех воркерских БД — передавай `$db->getDatabaseName()`.
- `RouteConformanceTest` на `RefreshDatabase`; тест с upload вынесен в `RouteConformanceLiveTest` (`DatabaseMigrations`).
- Матрицы `AuthorizationMatrix*` разбиты на 4 файла через `MatrixRows::shard`.

Цифры (mysql, `tests/Integration`, 2184 теста): 183 с → 119 с (16 воркеров), 113 с при 24. Полный корневой набор, 3246 теста:
mysql 276 с, pgsql 202 с, sqlite 219 с по отдельности; `scripts/t all --keep` 434 с. Serial-прогон Security на MySQL был 20–35 мин, стал 116 с.

## Задача этой сессии: убрать оставшиеся длинные хвосты

Время прогона теперь равно самому долгому файлу (ParaTest делит по файлам, `--functional` в Pest 5 падает на `realpath()`).
Сумма времён тестов mysql Integration ~1480 с, при 16 воркерах пол ~92 с, факт 119 с. Самые долгие файлы (mysql, секунды):

| Файл | с | Почему |
|---|---|---|
| `tests/Integration/Bench/DirectRunnerTest.php` | 92 | 8 кейсов, форкает воркеры, нужны реальные коммиты (`DatabaseMigrations`) |
| `tests/Integration/Schema/UninstallTest.php` | 71 | пересоздаёт схему |
| `tests/Integration/Bench/DatasetGeneratorTest.php` | 68 | генерирует датасет в каждом тесте (`RefreshDatabase`) |
| `tests/Integration/Schema/PopulatedBaselineTest.php` | 54 | |
| `tests/Integration/Security/VisibilityMatrixTest.php` | 48 | 175 кейсов — кандидат на `MatrixRows::shard` |
| `tests/Integration/Schema/TwoSpaceMatrixTest.php` | 47 | |
| `tests/Integration/ConfigurationCompilerTest.php` | 47 | |
| `tests/Integration/Schema/DoctorCapabilitiesTest.php` | ~90 до правок | |
| `packages/forum/tests/Feature/ForumReauthorizeRaceTest.php` | 95 | 23 теста по ~4 с, forum целиком 96 с |
| `tests/Integration/Security/AuthorizationMatrixUploadShard*Test.php` | ~30 каждый | upload не работает в транзакции, 7 с на тест |

Что известно о цене теста на MySQL: `DatabaseMigrations` = `migrate:fresh` + откат на каждый тест, около 140 `CREATE TABLE` и 80 `DROP`,
7 с даже на пустом сервере (на pgsql 2.8 с). Настройки mysqld (tmpfs, `skip-performance-schema`, `innodb_file_per_table=0`,
buffer pool) ничего не дали — не повторяй. Один сервер БД не бутылочное горлышко (mysqld ~370% CPU из 32 ядер), шардирование по
контейнерам и template-DB для воркеров оценены как <3% выигрыша и не делались.

### Что сделать

1. Для каждого файла из таблицы выясни, ПОЧЕМУ он медленный (число тестов × цена теста, что делает `beforeEach`), и выбери:
   - разбить датасет на файлы (`MatrixRows::shard` или аналог), если кейсов много и они независимы;
   - заменить `DatabaseMigrations` на `RefreshDatabase`, если реальные коммиты не нужны (проверь: красный без правки не обязателен, но
     зелёный на mysql и pgsql обязателен; upload и форк воркеров реальные коммиты требуют — там оставь);
   - построить схему один раз на процесс и чистить данные (truncate) вместо пересоздания схемы, если тесту нужна коммитящаяся БД.
     Осторожно: DDL на MySQL неявно завершает транзакцию, схема не должна дрейфовать между тестами.
2. После каждой правки проверяй только затронутый файл на mysql (`scripts/t mysql --keep -j 4 <путь>`), не весь набор. Эффект видно за
   1–2 минуты; не жди полного прогона на каждом шаге.
3. Число и имена тестов не должны меняться: сравни `pest --list-tests` до и после для затронутых файлов.
4. В конце один полный прогон `scripts/t all --keep` и таблица до/после (база: числа выше). Проверь заодно `scripts/t --changed` и `-p <пакет>`
   на пакетах `attachments`, `core`, `webhooks`, `poll` (на forum `-p` проверен), `scripts/t sqlite -p forum`.
5. Прогони `vendor/bin/pint` на изменённых файлах и `scripts/check-commits.sh --header "<заголовок>"` для заголовков коммитов.

## Ограничения

- Не меняй продуктовый код и семантику тестов; не ослабляй изоляцию и покрытие. Если ускорение требует компромисса, опиши его и спроси.
- Сокращённые прогоны evidence полного прогона не заменяют.
- `plan.py` на машине не найден: коммить обычным `git commit`, заголовок — Conventional Commits, английский ASCII, ≤100 символов
  (`scripts/check-commits.sh`), в конце `Co-Authored-By`. Без `Plan-Ref`, пока владелец не назовёт пункт плана.
- Коммить до чистого дерева, когда закончишь. Итог: таблица «до/после», список файлов, оставшиеся ограничения.
