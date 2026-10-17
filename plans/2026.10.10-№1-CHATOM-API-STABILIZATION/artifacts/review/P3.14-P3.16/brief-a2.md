# Review brief A2 — PLAN4 P3.15 packed consumers (read-only, без длинных прогонов)

Репозиторий: `/home/vostrikov/projects/packages/chatom`. Объём (коммиты `63a17f47` executor, `37e90680` fix glossary/zones,
`90741840` fix consumer-скрипта, `3db61953` smoke на sync-очереди; P3.16 `f221513a` в диапазоне — не твой объём):
`git diff 7eeb2196..3db61953 -- scripts/test-consumer-install.sh scripts/consumer-matrix-rows.php scripts/consumer-receipt.php scripts/check-js-pack.mjs scripts/test-typescript-reference-consumer.sh scripts/laravel-comments-scenario-runner.php tests/Consumer tests/Consumers packages/core/.gitattributes .github/workflows/ci.yml tests/zones.json CHANGELOG.md`.
Не изменяй файлы.

## Ограничение владельца на прогоны
Разрешено: `git`, `rg`, `cat`, `php8.4 -l <file>`, `bash -n <script>`, `node --check <file>`, `php8.4 scripts/consumer-matrix-rows.php tests/Consumer/matrix.json [id]`,
`node scripts/check-js-pack.mjs` (≤ 1 мин). Запрещено: `bash scripts/test-consumer-install.sh`, `composer test:*-consumer`, `composer create-project`,
`npm/pnpm install|pack|build`, docker, `scripts/t`, любые полные прогоны. Smoke и скрипты в этой сессии ещё ни разу не исполнялись целиком — ищи ошибки
статикой; каждое предположение без воспроизведения помечай `PLAUSIBLE`.

## Что сделано
- `scripts/test-consumer-install.sh` (переписан): архив `axiomasoft/chatom` из `git ls-files -co --exclude-standard` packages/core (+ `.gitattributes`
  export-ignore `modules/*/tests`, `modules/*/js`, `vite.aliases.ts`, `infection.json5`, BC-конфиг) → `composer archive` → `tests/Consumer/archive-check.php`;
  на строку матрицы: `composer create-project laravel/laravel --no-dev`, artifact repo, `require --update-no-dev`, `dump-autoload --classmap-authoritative`,
  `record_runtime` (`composer why` для ext-curl/ext-fileinfo/ext-redis/symfony/process/predis, `installed.json dev=false`, minimal: без curl/redis),
  `config/chatom.php` с модулями профиля, `chatom:install --no-interaction`, `migrate`, smoke uncached → `optimize` → smoke → `optimize:clear` → smoke, diff.
  `runtime: minimal` — та же процедура внутри `chatom-consumer-php84-minimal` (alpine php84 без curl/redis/pcntl/posix,
  `tests/Consumer/docker/minimal/Dockerfile`; репозиторий смонтирован ro по своему пути, work root rw, хостовый composer phar ro, `--user uid:gid`,
  пустой `DOCKER_CONFIG`). pgsql-строки: `CONSUMER_PGSQL_DOCKER=1` → одноразовый `postgres:16-alpine`. `trap cleanup` удаляет образы.
- `tests/Consumer/smoke.php` (переписан): провайдеры, точный набор `chatom.modules`, след неактивного модуля (routes/commands/config/plugins/migrations),
  send/history/read через `Channels`/`Messages`/`ReadState`, `chatom:relay`, операции модулей (poll vote через `ExtensionActionService::act`, attachments
  upload PNG через `AttachmentService::upload`, voice-message upload WAV с `FakeMediaProbe` через `MediaProbes`, webhooks register + relay с `Http::fake` и
  `DnsResolver` stub, forum `POST /api/v1/chatom/forum/topics` через HTTP kernel), `chatom:doctor --json` без `error`.
- `tests/Consumer/projects/<7 профилей>/composer.json` (`extra.chatom.modules`; voice-message = attachments + voice-message), `tests/Consumer/matrix.json`
  (13 строк, новые: core-minimal, l12 full, pgsql full; убраны batteries/forum-poll, их receipts удалены), `.github/workflows/ci.yml` строки.
- `scripts/consumer-matrix-rows.php` — неизвестный `CONSUMER_ROW_ID` теперь exit 1 (раньше «ничего не запустили» = зелёный; CI держал несуществующую строку).
- `scripts/consumer-receipt.php` — `profile`, `runtime`, `evidence.{archive_check, runtime, smoke}`.
- npm: `tests/Consumers/TypeScript/fixtures/packed/{src/*.ts (13 consumers), tsconfig.json (skipLibCheck false), check-graph.mjs}` — esbuild bundle +
  правила графа (headless без vue/react/echo/third-party, модуль без чужого модуля); `scripts/test-typescript-reference-consumer.sh` ставит tarball + peers
  версий workspace, `tsc --noEmit`, check-graph, receipt `subpaths`. `scripts/check-js-pack.mjs` — CSS/widget exports покрыты `sideEffects`.
- `tests/Consumers/Laravel/PackedConsumerMatrixTest.php` (профили/receipts/evidence), `TypeScriptReferenceConsumerTest` (subpaths),
  `scripts/laravel-comments-scenario-runner.php` + тест: core-only = webhooks неактивен (D8), а не «класса провайдера нет».
- Отклонение от scope (записано в плане): ext-fileinfo и symfony/process — требования laravel/framework (league/mime-type-detection, прямой require);
  core-only в окружении без них невозможен без `--ignore-platform-req` (запрещён). Вместо этого: minimal без curl/redis + `composer why` доказывает, что
  `axiomasoft/chatom` их не требует.

## На что смотреть (приоритет)
1. **smoke.php против реальных API** (сверить сигнатуры в `packages/core/src` и `packages/core/modules/*/src`): `ChatomConfig::set` после bootstrap на
   закэшированном config/definitions; `CreateChannel`/членство создателя; `MessageHistory` → `Page::$items` (`MessageView::$id->value`); `ReadState::unreadCount`
   после `markRead`; документ poll-ноды и `ExtensionActionService::act(Message, …)`; capability `attachments` в default space по умолчанию; finfo для
   44-байтного WAV (`audio/x-wav`?) → `MediaKind::Voice`; порядок `bind(MediaProbes)` и разрешения `AttachmentService` (singleton?); webhooks: путь доставки (smoke ставит
   `queue.default=sync` в рантайме; skeleton `.env` = database queue), подпись `webhook-signature`, egress-политика https/DNS; forum: права на create-topic
   для нового актора, URI с prefix, тело/статус 201; `chatom:doctor` JSON-формат; повторяемость вывода в трёх режимах (diff); `getenv('CHATOM_MODULES')` vs
   `env()` в закэшированном config.
2. **Скрипт.** `set -euo pipefail` + функции в subshell, экспорт переменных между строками, `docker_cmd` + `sg docker -c` + `printf %q`, nested rw-mount
   внутри ro, `--user` без passwd-записи (composer/git HOME), имена alpine-пакетов, `chatom:install` в `--no-interaction` (choice/confirm), `composer why`
   парсинг, `installed.json` поля, `minimal`-строка без проверки PHP версии хоста, сохранность `IMAGES_BUILT` между вызовами, pgsql-ветка.
3. **archive-check.php и .gitattributes.** Семантика Composer `export-ignore` с `*` (`/modules/*/tests`), нет ли пропуска нужного (stubs, docs, routes,
   resources/contracts), регэксп запрещённых путей, проверка migrations по basename.
4. **npm.** Правила `check-graph.mjs` (classify, `.pnpm` пути, chunk-файлы, widget самодостаточен), версии peers из workspace (`workspace_version esbuild`
   через vite), `skipLibCheck: false` и `types: []`, `verbatimModuleSyntax` для side-effect CSS импортов, receipt + `TypeScriptReferenceConsumerTest`.
5. **Гейты.** `PackedConsumerMatrixTest` ↔ фактический формат receipt (`php -m` → lowercase, `optional_dependencies` как список пакетов), CI-строки ↔ матрица,
   `consumer-matrix-rows.php` exit 1, LaravelReferenceConsumerTest `no_delivery_runtime`.
6. Обоснованность отклонения ext-fileinfo/symfony/process и достаточность доказательства G1 «без optional extension».

## Формат ответа
Первая строка — вердикт `PASS`/`FAIL`. Затем находки по убыванию серьёзности: `### N. Severity — заголовок`, `file:line`, сценарий (вход → неверный
результат), воспроизведение или `PLAUSIBLE`. В конце — что проверено и признано корректным (кратко).
