FAIL

### 1. High — гейты Consumers падают на закоммиченных receipts

`tests/Consumers/Laravel/PackedConsumerMatrixTest.php:52`, `tests/Consumers/TypeScript/TypeScriptReferenceConsumerTest.php:32`, `tests/Consumers/Laravel/LaravelReferenceConsumerTest.php:25`. Сьют `Consumers` входит в `phpunit.xml` и в CI-job `test`.

На `3db61953` матрица требует evidence, а файлы receipts — прежнего вида.

- Нет файлов `cell-php84-l13-sqlite-core-minimal.json`, `cell-php84-l12-sqlite-full.json`, `cell-php84-l13-pgsql-full.json`. `PackedConsumerMatrixTest` делает `toBeFile()` и останавливается.
- Остальные девять non-acme receipts (включая `cell-php84-l13-sqlite-core.json` и закоммиченный `cell-php84-l13-sqlite-full.json`) без `profile` и без `evidence`. Ожидаются `profile`, `archive_check` с префиксом `archive-check: ok`, `runtime.no_dev === true`, строки smoke.
- `typescript-forum-npm-pack.json` не содержит `subpaths`. Тест сравнивает ключи `subpaths` со всеми `fixtures/packed/src/*.ts` (13 файлов) и затем читает `$receipt['subpaths']`.
- `laravel-comments-php84-l13-sqlite.json:28` по-прежнему хранит `optional_absent.no_delivery_provider: true`. Тест читает `no_delivery_runtime`. Сценарий в `scripts/laravel-comments-scenario-runner.php:72` уже пишет новый ключ, receipt не обновлён.

Воспроизведение: `git ls-tree --name-only 3db61953 tests/Consumer/receipts/` и `git show 3db61953:tests/Consumer/receipts/cell-php84-l13-sqlite-full.json` (ключей `profile` и `evidence` нет). В рабочем дереве изменён только `cell-php84-l13-sqlite-full.json` (не в коммите, `observed_at` `2026-10-15T19:45:59`); даже с ним TS- и Laravel-receipts и остальные строки матрицы остаются красными.

### 2. Medium — строка pgsql full есть в матрице и отсутствует в CI

`tests/Consumer/matrix.json:13` — `cell-php84-l13-pgsql-full`. `.github/workflows/ci.yml:342` в job `consumer-install-postgres` задаёт только `CONSUMER_ROW_ID: cell-php84-l13-pgsql-core`.

SQLite-матрица и floor Laravel 12 содержат новые `core-minimal` и `l12-sqlite-full`. Полный профиль на PostgreSQL не запускается ни одним job. Воспроизведение: сверка этих двух файлов.

### 3. Low — `classmap_authoritative` в receipt не проверяет флаг

`scripts/test-consumer-install.sh:203` пишет `"classmap_authoritative" => is_file(.../vendor/composer/autoload_classmap.php)`. Этот файл появляется и после `dump-autoload --optimize` без `--classmap-authoritative`. Команда на строке 255 флаг передаёт, но `PackedConsumerMatrixTest.php:64` принимает существование файла за доказательство режима. Снятие флага оставляет зелёный receipt.

## Проверено и признано корректным

Синтаксис: `php8.4 -l` для smoke, archive-check, обоих PHP-скриптов receipt/matrix и scenario-runner; `bash -n` для обоих shell-скриптов; `node --check` для `check-js-pack.mjs` и `check-graph.mjs`. Неизвестный `CONSUMER_ROW_ID` у `consumer-matrix-rows.php` даёт exit 1.

Сигнатуры smoke совпадают с кодом. `SendMessageResult::$message`, `Page::$items`, `MessageView::$id` типа `MessageId`. Создатель канала садится как owner. `MarkRead` / `UnreadCount` принимают `ActorRef`. Документ poll (`instanceId` `smoke-poll`, vote `A`) проходит `DocumentValidator` и `PollData`. `ExtensionActionService::act(Message, …)` совпадает. Capability `attachments` с `defaultEnabled: true` включается компилятором, если фича не задана (`ConfigurationCompiler.php:260`). `audio/*` становится `MediaKind::Voice`; spoof-проверка режет только `image/`. `MediaProbes` и `MediaProbe` — `bind`, не singleton; повторный `bind` до `AttachmentService::upload` подставляет `FakeMediaProbe`, образ без probe для Image возвращает факты как есть. `Bus::dispatch(DeliverWebhook)` без своего connection, `queue.default=sync` читается в момент dispatch; заголовок `webhook-signature`; публичный `93.184.216.34` проходит egress. `creator_role=member` имеет `create_topic`; префикс маршрутов в конфиге — `api/v1/chatom`. `chatom:doctor --json` кладёт `findings[].severity`; sqlite-unverified — `info`. Неактивный модуль выходит из `register()` до `mergeConfigFrom`. `ChatomConfig::set` пишет в repository и сбрасывает singleton’ы `Chatom\`. `optimize` вызывает `chatom:optimize` через `ServiceProvider::optimizes`. Незакоммиченный receipt full-строки содержит `webhooks: … delivered=ok`, `poll: vote=ok`, `attachments: … type=image`, `voice-message: … duration_ms=18342`, `forum: create-topic=201`, `doctor: errors=0` — в этой сессии smoke не перезапускался.

Скрипт: `install_and_smoke` в subshell, экспорты `CHATOM_*` и sqlite-`DB_*` не текут между строками; pgsql-docker делает `unset` в `stop_postgres`; `--inside` не ставит trap и не трогает образы; `IMAGES_BUILT` живёт в родительском процессе. `chatom:install` при `--no-interaction` берёт default у `choice` и `true` у `confirm`. `export-ignore` для `/modules/*/tests` и `/modules/*/js` согласован с запретом в `archive-check.php:76`; каталог owners включает `src`, `resources`, `config`, `database`, `routes`, `stubs` (docs/js отфильтрованы).

npm: `classify` берёт последний `node_modules/` (подходит для `.pnpm`); виджет в правиле имеет `core`+`vue`+`widget`; CSS-импорты — side-effect import при `verbatimModuleSyntax`; `sideEffects` пакета покрывает `**/*.css` и `./dist/widget/*`. `workspace_version` резолвит peer через `require.resolve('vite')`.

Отклонение G1 обосновано кодом: `ext-fileinfo` и `symfony/process` остаются в minimal-образе, потому что их тянет Laravel (`league/mime-type-detection`, прямой require `laravel/framework`); `composer why` падает, если в списке есть `axiomasoft/chatom`. Доказательство «процесс без ext-curl/ext-redis» — строка `runtime: minimal`, её receipt в коммите отсутствует (находка 1). Незакоммиченный full-receipt показывает пустые `ext-curl` / `ext-redis` / `predis/predis` и чужих владельцев у fileinfo и process; хостовый `php -m` при этом curl и redis содержит.