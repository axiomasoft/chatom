# P00 — implementation dossier (дизайн 2026-09-26, доработка P00.1/P00.2 — 2026-09-27)

Нормативное приложение к `phases/P00/P00.md` и `P00.1`–`P00.5` по стандарту детализации (`plan.md` §2).
Исполнитель implementation-items (P00.1, P00.2) читает: свой item → §1 → §2 → §3 → свою секцию §4 → §5 →
`artifacts/P00-design/examples.md`. Готовый код лежит в `artifacts/P00-design/code/P00/**` и копируется **1:1** в
`artifacts/P00/**` (пути совпадают после префикса). Всё, что названо фактом, получено командой на коммите
`18fdea8` (раздел «Воспроизвести» каждой таблицы); `VERIFY-AT-EXEC` — факт, проверяемый только в окружении
исполнения, с предписанной реакцией на каждый исход. P00.3–P00.5 — frontier-items: их варианты, критерии и
acceptance — в самих item-контрактах (runbook не требуется, `plan.md` §2 «Пропорциональность» п.4).

## 0 Self-check (тест самодостаточности)

| Вопрос | P00.1 | P00.2 |
|:--|:--|:--|
| Какие факты исполнитель ищет сам? | Нет. Команды, пакеты, workspaces, зоны мутаций, формат вывода, F01-числа — §2/§3; скрипт готов (`code/P00/scripts/baseline.sh`). Сами метрики (время тестов, PHPStan-ошибки, MSI) — это и есть измерение item, не поиск. | Нет. Скрипты готовы и прогнаны на `18fdea8`; эталон вывода — `artifacts/P00-design/facts/surface-catalog.expected.json` + `summary.json`. |
| Какие решения остаются исполнителю? | Нет (§5 D-P00-01…13): список расширений образа, конфиг PHPStan, бюджет мутаций, формат JSON/MD, что считать crash, реакции §4. | Нет (§5 D-P00-03…09): парсер, слияние TS, правила `layer`/`used_by`/foreign/ownership, детерминизм. |
| Чем доказывается готовность? | Validation P00.1 (jq-проверки структуры, commit, 18 PHPStan-записей со статусом, `bash -n`, чистый worktree) + `drift == []` при неизменном продукте. | Validation P00.2: `cmp` двух прогонов, равенство эталону (`del(.generator)`), независимый подсчёт типов = 537, контрольные FQCN. |

## 1 Окружение исполнения

- Хост (проверено 2026-09-27): PHP 8.3.33 (без pcov), Composer 2, Node v22.11.0, npm, jq 1.7, docker CLI.
  `composer.lock` и `clients/package-lock.json` в `.gitignore` — каждая установка = `composer update`/`npm install`.
- **`VERIFY-AT-EXEC` docker.** При дизайне `docker ps` → `permission denied` (`/var/run/docker.sock`), контекст
  `desktop-linux` без демона. Проверка: `docker context show && docker ps`. Реакция: ошибка → **стоп**, попросить
  владельца один раз: `docker context use default && sudo usermod -aG docker $USER` + перелогин (`newgrp docker`).
  Не обходить sudo, не мерить на хостовом PHP 8.3 (baseline обязан быть на PHP 8.4 + pcov).
- Переменные (одинаковы для P00.1/P00.2; `$SCRATCH` — scratchpad сессии, не репозиторий):
  ```bash
  REPO=$(git rev-parse --show-toplevel)
  PLAN="$REPO/plans/2026.09.26-№1-CHATOM-STABLE-API"
  SCRATCH=<scratchpad сессии>            # абсолютный путь вне $REPO
  ```
- Образ: `docker build -t chatom-php84 "$PLAN/artifacts/P00/env"` (после копирования кода, §4 P00.1 шаг 2).
- Обёртка PHP с доступом к git worktree (нужна P00.2 — скрипт каталога вызывает `git ls-files` внутри контейнера;
  файл `.git` worktree ссылается на абсолютный путь `$REPO/.git/worktrees/<name>`, поэтому `.git` монтируется по тому же пути):
  ```bash
  PHP84G=(docker run --rm -v "$WT":/app -v "$PLAN":/plan -v "$REPO/.git":"$REPO/.git" -w /app \
          -u "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer -e HOME=/tmp --network host chatom-php84)
  ```
  P00.1 использует обёртку `PHP84` внутри `baseline.sh` (без `/plan` и `.git` — git там не нужен).

## 2 Карта кода (что читают/запускают P00.1–P00.2; ничего из этого не меняется)

| Файл | Что сейчас (`18fdea8`) | Кто использует |
|:--|:--|:--|
| `composer.json:68–95` | scripts: `test` = `pest` (memory 1G), `test:types` = `pest --type-coverage --min=98`, `analyse` = `phpstan analyse --memory-limit=1G`; `php ^8.3`; dev: pest `^4.0`, testbench `^9\|^10\|^11`, phpstan `^2.0`, larastan `^3.0`, type-coverage `^4.0` | P00.1 |
| `phpstan.neon:5,11` | level 6, paths только core/poll/forum/voice; 1 ignore `HasChatomPanel` | P00.1 (не используется для измерения — D-P00-07) |
| `phpunit.xml:13–30` | suites Unit/Feature/Performance/Arch/Consumers; `<source>` = только `packages/core/src` | P00.1 (coverage = core) |
| `tools/quality/composer.json` | `infection/infection ^0.31`, `axioma-studio/chatom @dev` через path-repo `../../packages/*` | P00.1 шаг infection |
| `tools/quality/infection.json5:15,19` | `minMsi 0`, `testFramework "pest"` (адаптера нет — `research/P00-design-rag.md` E5), 4 каталога core | P00.1 |
| `.github/workflows/ci.yml:143–178` | job `coverage`: PHP 8.4 + pcov, `pest --coverage --min=90` | эталон pcov-запуска |
| `.github/workflows/ci.yml:510–537` | job `quality-mutation`: `composer exec infection -- run --configuration=infection.json5 --only-covered --min-msi=0 --no-progress` из `tools/quality` | P00.1 повторяет as-configured |
| `clients/package.json:7–16` | npm workspaces: client, forum, vue, poll, voice, react, widget, playground (8) | P00.1 JS, P00.2 TS |
| `tests/Arch/Support/ArchitectureGateScanner.php:23,40,65,76` | константы `COMPANION_PREFIXES`, `IMPLEMENTER_PUBLIC_PREFIXES` (21), `IMPLEMENTER_PUBLIC_CLASSES` (3), `INTERNAL_CORE_PREFIXES` (8); namespace `Chatom\Tests\Arch\Support` | P00.2 `layer` |
| `tests/Arch/__snapshots__/api-surface.snapshot.php` | `return array(...)`; секции `contracts`(31) `facade`(10) `exceptions`(38) `enums`(30) `packages`(10) `config`(91) `routes`(47) `commands`(13) `publish_tags`(2) `middleware`(1) | P00.2 `in_api_snapshot` (FQCN-секции — первые четыре) |
| `packages/core/src/Events/EventFamilyRegistry.php:78+` | 15 вызовов `self::fact('<wire>', …)` с литералом | P00.2 `event_wire` |
| `packages/core/resources/contracts/events/*.json` | 22 файла (21 схема + `envelope.json`) | P00.2 `event_wire` (`file:<name>`) |
| `packages/*/config/*.php` | `core/config/chatom.php`, `forum/config/forum.php`, `voice/config/voice.php` | P00.2 `config_keys` |
| `packages/*/routes/*.php` | core, attachments, forum, presence, search (`api.php`) | P00.2 `routes` |

## 3 Предвычисленные факты (`18fdea8`)

Воспроизвести (дизайн, host PHP 8.3 — для статических фактов достаточно):
`git worktree add --detach $S/wt HEAD && composer -d $S/wt update --no-interaction --prefer-dist --no-progress`,
затем команды из подписи таблицы.

### 3.1 Резолв при дизайне (host PHP 8.3; P00.1 фиксирует свой резолв под PHP 8.4)

| Пакет | Версия | Примечание |
|:--|:--|:--|
| laravel/framework | v13.33.0 | |
| orchestra/testbench | v11.3.0 | |
| pestphp/pest | v4.7.8 | + `pestphp/pest-plugin-mutate` v4.0.1 (транзитивно) — Pest-native mutation доступен без установки |
| phpunit/phpunit | 12.5.33 | |
| phpstan/phpstan | 2.2.16 | level 10 = `max` (E1) |
| larastan/larastan | v3.12.2 | |
| rector/rector | 2.6.7 | |
| nikic/php-parser | v5.9.0 | `composer why`: pest-plugin-mutate, php-code-coverage, psysh, sebastian/complexity, sebastian/lines-of-code — **всегда есть** (D-P00-03) |

### 3.2 Размер кода (`git ls-files 'packages/<p>/src/*.php' | xargs cat | wc -l`) — совпадает с F01, drift = 0

| p | files | lines |
|:--|--:|--:|
| core | 342 | 26 855 |
| delivery | 27 | 3 117 |
| attachments | 8 | 906 |
| presence | 5 | 442 |
| search | 4 | 330 |
| push | 1 | 16 |
| forum | 136 | 11 332 |
| poll | 9 | 1 205 |
| voice | 5 | 559 |

`full` — metapackage без `src` (0 файлов, исключён из `PACKAGES`). Клиенты: 167 файлов `.ts/.tsx/.vue` в
`clients/*/src` (по workspace — `artifacts/P00-design/facts/baseline-host-size-js.json`).

### 3.3 Каталог поверхности — эталон (`artifacts/P00-design/facts/surface-catalog.summary.json`)

Команда: `node ts-imports.mjs --root=$WT --out=ts.json && php surface-catalog.php --root=$WT --out=cat.json --ts=ts.json`
(дважды → `cmp` = 0; время ≈ 2 с). Полный эталон без `generator`: `facts/surface-catalog.expected.json` (273 606 байт).

| Метрика | Значение |
|:--|:--|
| типов всего | **537** (= независимый `grep -hcE '^(final \|abstract \|readonly )*(class\|interface\|enum\|trait) '` = 537 = F01) |
| по пакетам | core 342 · forum 136 · delivery 27 · poll 9 · attachments 8 · presence 5 · voice 5 · search 4 · push 1 |
| по видам | class 462 · enum 34 · interface 31 · trait 10; final 436 · abstract 4 · readonly 207 |
| `layer` | implementer-public 221 · unknown 211 · internal-core 59 · contract 31 · data 14 · facade 1 |
| `in_api_snapshot` | 99 |
| `foreign_namespace` | 44: delivery 27 · attachments 8 · presence 5 · search 4 (core/forum/poll/voice/push — 0) |
| `imports.php` (from→to, count) | forum→core 225, forum→attachments 1; delivery→core 66; attachments→core 45; search→core 22; poll→core 21; presence→core 14; voice→core 8; **core→attachments 4** |
| `imports.ts` | vue→client 45; react→client 17, react→vue 1 (`@chatom/vue/style.css`); forum→client 5/vue 4/poll 1; poll→client 3/vue 4; voice→client 3/vue 2; widget→client 2/vue 3; playground→client 9/vue 9/forum 4/poll 3/voice 2 |
| `external_refs` | 0 (нет ссылок на несуществующие `Chatom\*`) |
| `ownership` | tables 28 · routes 47 · event_wire 37 (15 литералов реестра + 22 файла) · config_keys 35 · artisan 13 · publish_tags 4 |
| `unresolved` | 14: table 5 (`PanelTablesBuilder.php:114,149` — `$panel->table($entity)`/`$tableName`; миграции delivery `:14` ×3 — `$this->table()`), config 9 (`Panels/Panel.php:334,355,590`, `Support/Config.php:22,32,81,89,291`, `forum/.../ContentLimitsPipe.php:121`) |
| контроль | `Chatom\Models\Attachments\Attachment`: package `attachments`, used_by `[core, forum]`; `Chatom\Support\PanelTransaction`: package `core`, used_by `[attachments, delivery, forum]` |
| конфликты владения | таблицы delivery (`outbox`, `webhook_endpoints`, `webhook_deliveries`) и `attachments` объявлены в core (`PanelTablesBuilder`), миграции delivery — unresolved (F01 §Связность) |

### 3.4 PHPStan level 10 — проба конфига при дизайне (host PHP 8.3, `level-max.neon.dist`)

`vendor/bin/phpstan analyse -c phpstan-p00.neon packages/<p>/src --level=10 --no-progress --error-format=json --memory-limit=2G`:
push → exit 0, `{"errors":0,"file_errors":0}`; search → exit 1, `{"errors":0,"file_errors":4}`. Вывод: конфиг (larastan
extension без paths/ignores) валиден; exit 1 = найдены ошибки (статус `ok`), не crash. Полные числа — измерение P00.1.

### 3.5 JS (host Node 22; `ONLY=size,js` прогон `baseline.sh` при дизайне, из чистых `dist`)

Сырой результат: `artifacts/P00-design/facts/baseline-host-size-js.json`. `npm install` exit 0; все 8 workspaces —
typecheck/test/build exit 0; `dist_bytes`: client 738 655 · vue 484 309 · poll 34 224 · voice 37 535 · forum 313 980 ·
react 147 425 · widget 2 325 647 · playground 293 688. Файлов `src/*.{ts,tsx,vue}`: vue 71 · forum 25 · react 25 · client 21 ·
playground 12 · widget 5 · poll 4 · voice 4 (= 167).

**Находка F-P00-01 (порядок сборки).** Порядок workspaces в `clients/package.json` (`client, forum, vue, …`) ставит `forum`
раньше `vue`/`poll`, от `dist` которых он зависит: из чистого состояния `forum` typecheck exit 2 / test exit 1 / build exit 2
(`TS2307 Cannot find module '@chatom/vue'`). Это не дефект продукта, а порядок; `baseline.sh` идёт в топологическом порядке
по рёбрам `ts-imports` (`client vue poll voice forum react widget playground`). Для корневых `npm run … --workspaces` тот
же риск — вход `PLAN2.P02.7` (pnpm-workspace с топологическим `-r`).

## 4 Runbooks и failure playbooks

### P00.1 — Baseline на коммите

| # | Команда | Ожидание | При расхождении |
|--:|:--|:--|:--|
| 1 | `docker context show && docker ps` | без ошибки | §1 VERIFY-AT-EXEC: стоп, запрос владельцу |
| 2 | `mkdir -p "$PLAN/artifacts/P00" && cp -r "$PLAN/artifacts/P00-design/code/P00/env" "$PLAN/artifacts/P00-design/code/P00/phpstan" "$PLAN/artifacts/P00/" && mkdir -p "$PLAN/artifacts/P00/scripts" && cp "$PLAN/artifacts/P00-design/code/P00/scripts/baseline.sh" "$PLAN/artifacts/P00/scripts/"` | 4 файла Files P00.1 на месте, `diff -r` с дизайном пуст для них | — |
| 3 | `docker build -t chatom-php84 "$PLAN/artifacts/P00/env"` | exit 0 | playbook F1 |
| 4 | `docker run --rm chatom-php84 php --ri pcov \| grep -q 'PCOV support => Enabled'` | exit 0 | F1 |
| 5 | `WT="$SCRATCH/chatom-p00-baseline"; git worktree add --detach "$WT" HEAD` | worktree на HEAD | путь занят → `git worktree remove --force "$WT"` и повтор |
| 6 | `WT="$WT" PLAN="$PLAN" DRY_RUN=1 bash "$PLAN/artifacts/P00/scripts/baseline.sh" > "$SCRATCH/p00-dry.txt"` | 58 строк `DRY:`; `grep -c 'vendor/bin/phpstan analyse'` = 18, без `--level=10` — 0 (эталон — examples §3) | расхождение → код скопирован не 1:1 (шаг 2) |
| 7 | `WT="$WT" PLAN="$PLAN" bash "$PLAN/artifacts/P00/scripts/baseline.sh"` | exit 0 за 60–120 мин; `findings/P00/baseline.{json,md}` | F2–F6; прерван → перезапуск шага 7 (фрагменты перезаписываются) |
| 8 | Validation P00.1 (все пункты) | зелёные | F7 |
| 9 | `git worktree remove --force "$WT" && git worktree prune` | `git worktree list` без `chatom-p00-baseline` | — |

**Failure playbook P00.1**

| # | Симптом | Класс | Реакция |
|:--|:--|:--|:--|
| F1 | `docker build` падает на `pecl install pcov-1.0.12` / нет сети | environment | повтор 1 раз; снова — стоп и эскалация (не менять версию pcov без D#) |
| F2 | `composer update` в контейнере падает (конфликт зависимостей под 8.4) | measurement | не чинить: фрагмент `resolution.composer_update.exit_code≠0`, остальные шаги PHP получат ошибки — это baseline; `Limits` содержит причину (первая строка ошибки из `raw/composer-update`) |
| F3 | PHPStan: exit >1 или вывод не JSON | measurement | статус `crash` пишет скрипт сам; не повышать память сверх 2G, не менять конфиг |
| F4 | `infection` падает с ошибкой адаптера `pest` | ожидаемо (E5) | это и есть результат `infection_as_configured`; `first_error_line` заполнен |
| F5 | мутации дольше бюджета 1800 с | ожидаемо | скрипт сам ставит `scope: reduced` и `skipped-budget`/`timeout` зонам |
| F6 | `npm install` падает (сеть/peer) | measurement | exit code в `js_install`; typecheck/test/build тоже упадут — фиксируются как есть |
| F7 | Validation jq падает на структуре | defect of run | смотреть `$WT/var/p00-baseline/metrics/*.json`; недостающий фрагмент = шаг не запускался → `ONLY=<шаг>` повтор и `assemble` (повторный полный запуск шага 7) |
| F8 | `drift` не пуст при `git diff --quiet 18fdea8 HEAD -- packages` = 0 | defect | подсчёт размеров неверен → стоп, сравнить с §3.2 командой из подписи |

### P00.2 — Каталог поверхности и зависимостей

| # | Команда | Ожидание | При расхождении |
|--:|:--|:--|:--|
| 1 | `docker image inspect chatom-php84 >/dev/null` | образ есть (P00.1 шаг 3) | собрать по P00.1 шаг 3 |
| 2 | `mkdir -p "$PLAN/artifacts/P00/scripts" && cp "$PLAN/artifacts/P00-design/code/P00/scripts/"{surface-catalog.php,ts-imports.mjs} "$PLAN/artifacts/P00/scripts/"` | 2 файла, `sha256sum surface-catalog.php` = `7295d190…86ca` (эталон `generator.script_sha256`) | иное → копия не 1:1 |
| 3 | `WT="$SCRATCH/chatom-p00-catalog"; git worktree add --detach "$WT" HEAD && "${PHP84G[@]}" composer update --no-interaction --prefer-dist --no-progress` | exit 0 | F1 P00.1 / сеть — повтор 1 раз, затем стоп |
| 4 | `"${PHP84G[@]}" git -C /app rev-parse HEAD` | = `git rev-parse HEAD` хоста | VERIFY-AT-EXEC F9 |
| 5 | `mkdir -p "$WT/var/p00" && node "$PLAN/artifacts/P00/scripts/ts-imports.mjs" --root="$WT" --out="$WT/var/p00/ts.json"` (×2 в `ts-1/2.json`, `cmp`) | `cmp` = 0 | F10 |
| 6 | `"${PHP84G[@]}" php /plan/artifacts/P00/scripts/surface-catalog.php --root=/app --out=/app/var/p00/cat-1.json --ts=/app/var/p00/ts.json`, затем то же в `cat-2.json` | exit 0; `cmp cat-1.json cat-2.json` = 0 | exit 3 → F11; иное → F12 |
| 7 | `git diff --quiet 18fdea8 HEAD -- packages tests/Arch clients && diff <(jq -S 'del(.generator)' "$WT/var/p00/cat-1.json") <(jq -S . "$PLAN/artifacts/P00-design/facts/surface-catalog.expected.json")` | пусто | продукт менялся после `18fdea8` → сравнить `summary` (examples §6) и объяснить разницу в md §Drift; продукт не менялся, но diff есть → F12 |
| 8 | `cp "$WT/var/p00/cat-1.json" "$PLAN/findings/P00/surface-catalog.json"` | файл в плане | — |
| 9 | написать `findings/P00/surface-catalog.md` по шаблону examples §7 (все числа — из `jq`-команд шаблона) | все секции | — |
| 10 | `git worktree remove --force "$WT" && git worktree prune` | worktree удалён | — |

**Failure playbook P00.2**

| # | Симптом | Реакция |
|:--|:--|:--|
| F9 | git в контейнере: `not a git repository`/`dubious ownership` | проверить, что `.git` смонтирован по тому же абсолютному пути (§1) и `-u` = uid хоста; если ошибка остаётся — запуск шага 6 хостовым `php` допустим **только** если `php -r 'require "'$WT'/vendor/autoload.php";'` проходит на хосте (PHP ≥ 8.3); иначе стоп и эскалация |
| F10 | `ts-imports.mjs` падает | Node < 18 → использовать Node хоста ≥ 22 (`node -v`); иначе стоп |
| F11 | exit 3 «nikic/php-parser is not installed» | vendor не установлен (шаг 3) → повторить шаг 3; не добавлять зависимость в manifests |
| F12 | расхождение с эталоном при неизменном продукте | стоп: скрипт или vendor-парсер ведут себя иначе → записать diff (первые 50 строк) в Completion Notes и эскалировать; не править эталон |

## 5 Решения дизайна (закрывают развилки P00.1/P00.2)

| # | Развилка | Решение |
|:--|:--|:--|
| D-P00-01 | Порядок | P00.1 → P00.2 → P00.3 → P00.4 → P00.5 (P00.2 использует образ P00.1; P00.3 читает каталог) |
| D-P00-02 | Источник кода | `artifacts/P00-design/code/P00/**` копируется 1:1 в `artifacts/P00/**`; правка кода при исполнении — только по failure playbook с записью в Completion Notes (меняет `script_sha256`) |
| D-P00-03 | Парсер PHP | только `nikic/php-parser` из `vendor` (v5.9.0 приходит через 5 пакетов, §3.1); token-fallback не пишется; отсутствие — стоп (exit 3) |
| D-P00-04 | Слияние TS | `ts-imports.mjs` пишет свой JSON; `surface-catalog.php --ts=<json>` кладёт `imports_ts` в `imports.ts` |
| D-P00-05 | `used_by` / счёт рёбер | `used_by` — пакеты-потребители **кроме** объявляющего; `imports.php[from][to].count` — число пар (файл, FQCN), `fqcns` — уникальные FQCN |
| D-P00-06 | `layer` | первое совпадение: `Chatom\Contracts\`→contract, `Chatom\Facades\`→facade, `Chatom\Data\`→data, `IMPLEMENTER_PUBLIC_CLASSES`/`_PREFIXES`→implementer-public, `INTERNAL_CORE_PREFIXES`→internal-core, иначе `unknown` (константы читаются из `ArchitectureGateScanner`, не копируются) |
| D-P00-07 | `in_api_snapshot` | FQCN — ключ секций `contracts`, `facade`, `exceptions`, `enums` снапшота (остальные секции не FQCN-ключевые) |
| D-P00-08 | foreign namespace | forum/poll/voice/push — сегмент после `Chatom\` ≠ `Forum/Poll/Voice/Push`; delivery/attachments/presence/search — все типы; core — сегмент ∈ {Forum, Poll, Voice, Push} |
| D-P00-09 | ownership | tables: `create` у schema builder (`Schema::create`, `$schema->create`, `X::schema(..)->create`, `Schema::connection(..)->create`) с аргументом-литералом, `$panel->table('x')` или строковой константой класса (`ForumFlag::TABLE`); `used_in` — `Schema::table`/`DB::table`/`->from`. config: ключи верхнего уровня `packages/*/config/<file>.php` → `<file>.<key>`; `config('a.b…')`/`Config::get` — первые 2 сегмента. publish_tags: 2-й аргумент `publishes()`. artisan: `$signature` (первое слово) / `#[AsCommand]`. routes: `Route::<verb>('<uri>')` в `routes/*.php`. event_wire: `self::fact('<wire>')` реестра + `file:<name>` схем. Нелитерал → `unresolved[]` (не угадывать) |
| D-P00-10 | Где исполняется baseline | `baseline.sh` на хосте; PHP-шаги — `docker run … chatom-php84`; JS — Node хоста; jq/git — хоста |
| D-P00-11 | Конфиг PHPStan | `level-max(-strict).neon.dist`: larastan extension, без `paths`/`ignoreErrors`/baseline; уровень и путь — CLI (`--level=10 packages/<p>/src`); exit 0/1 = `ok`, иное или не-JSON = `crash` |
| D-P00-12 | Мутации | Pest-native по 4 зонам в фиксированном порядке, общий бюджет 1800 с: зона получает `timeout <остаток>`; остаток ≤ 0 → `skipped-budget`; таймаут → `timeout`; любое из двух → `scope: reduced` |
| D-P00-13 | Образ | `php:8.4-cli` + `zip intl bcmath` + `pcov-1.0.12` + composer 2 + git/unzip; `memory_limit=2G`; других расширений нет (pdo_sqlite/sqlite3/mbstring/dom встроены) |

## 6 Для последующих фаз

- `PLAN2.P01`: образ `artifacts/P00/env/Dockerfile` → `$PHP84` (`research/P01-design.md` §1); `phpstan/*.neon.dist` — основа P01.1;
  `surface-catalog.php` — основа ownership gate P01.3 (правила D-P00-08/09 не дублируются молча).
- `PLAN2.P02`–`PLAN2.P04`: `findings/P00/surface-catalog.json` (`foreign_namespace` 44, рёбра `core→attachments` 4 и
  `forum→attachments` 1 — вход `PLAN2.D32`, `react→vue` CSS-ребро — вход P02.7).
- `PLAN3.P12`: числа PHPStan level 10 (+strict) и MSI — стартовая точка планки качества.
