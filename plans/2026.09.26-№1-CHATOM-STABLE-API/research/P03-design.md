# P03 — implementation dossier (дизайн 2026-09-26/27)

Нормативное приложение к `phases/P03/P03.md` и `P03.1`–`P03.6` по стандарту детализации
(`plan.md` §Rules). Исполнитель читает: свой item → §1 → §2 → нужные подразделы §3 → свою секцию §4 →
§5 → `artifacts/P03-design/examples.md` (готовый код/before-after). Факты получены на коммите `18fdea8`
(до P02) скриптами `artifacts/P03-design/scripts/*` (сырой вывод — `artifacts/P03-design/facts/*`) и тремя
сухими прогонами (`facts/dryrun-P03.md`). **Числа §3 — эталон формы**: на пост-P02 дереве они немного другие;
исполнитель сверяет классы расхождений по playbook, а не точные числа, кроме явно помеченных `=`.

`D=plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P03-design`, `A=plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P03`
(каталог исполнения, создаётся в P03.1). Все команды — от корня репозитория.

## 0 Self-check (тест самодостаточности)

| Вопрос | Ответ |
|:--|:--|
| Какие факты исполнитель ищет сам? | Нет. Карта модулей — `module-map-p03.csv` (557 строк: 336 core, 221 companions) и её генератор с правилами; список модулей (31) и public/exposed-раскладка — §3.2; правила переименования — `rename-rules-p03.csv` (21) + `term-exceptions-p03.tsv` (16); вхождения каждого правила по файлам — `facts/term-scan-{php,js,docs}.tsv`; коллизии — `facts/term-collide-*.tsv` (0 реальных); затрагиваемые гейты/тесты с точными правками — §2 и `examples.md`; классы падений из сухих прогонов — §4. Всё, что зависит от выходов P00/P02, регенерируется командой (P03.1 шаг 1, P03.4 шаг 1) с предписанной реакцией. |
| Какие решения остаются исполнителю? | Нет. Развилки — §5 (D-P03-01…26). Для строк glossary v1 сверх baseline (G##) механика задана (`rename-terms.php rules`), реакции на коллизию/не-доменный смысл — D-P03-19/20. |
| Чем доказывается готовность? | Validation items: `relayout.php verify`, `rename-terms.php verify` (exit 0), `collide-scope.php` (0), `fqcn-final.php` (exit 0), snapshot-дельта §3.3, `composer check`/`test:packages`/`test:golden` + `golden.php check-map`, `pnpm -r …`, glossary-гейт с негативным контролем. |

## 1 Окружение исполнения

- Как P02 (`research/P02-design.md §1`): `$PHP84` (контейнер PHP 8.4, P01), `$NODE24` (Node 24 + pnpm 12). Хост PHP 8.3
  годится только для read-only скриптов плана (`facts.php`, `module-map.php`, `rename-terms.php scan|collide|patterns`).
- **Тесты последовательно** (`vendor/bin/pest` без `--parallel`). Полный root-suite ≈ 2–3 мин (SQLite, dry run: 126 с).
- Инструменты плана (`$D/scripts/*`): `relayout.php` (перемещения классов), `rename-terms.php` (термины), `collide-scope.php`,
  `golden-map.php`, `baseline-renames.php`, `fqcn-final.php` (PHP), `glossary-gate-data.py` (Python 3 + PyYAML, как P00.3).
  PHP-скриптам нужен `nikic/php-parser ^5` (из `vendor/`, P02 §1; иначе `PHP_PARSER_AUTOLOAD=<autoload.php>`) и
  `nette/neon` (vendor PHPStan) для `baseline-renames.php`.
- Рабочий каталог инструментов — `var/p03/` (игнорируется, `var/`).
- **После каждого перемещения файлов/смены PSR-4:** `$PHP84 composer update 'axiomasoft/*' --no-interaction` (P02 урок: path-пакеты
  кэшируют PSR-4) и `$PHP84 composer dump-autoload`. Один `vendor/` на worktree: **не** копировать `vendor` hard-link'ами между
  worktree (dry run: Pest `DatasetMissing` из-за общего autoload).
- `git grep` с pathspec `'packages/*/src'` **не** рекурсивен (wildcard-pathspec совпадает с путём целиком) — используйте
  `'packages/*/src/**'` или `packages/`. `git grep -F` на git 2.43 молча не находит строки с `\E` (`Chatom\Enums\…`) —
  для проверок остатков используйте инструменты плана (`verify`), не `git grep -F`.
- В начале фазы (P03.1 шаг 0): `git rev-parse HEAD > $A/base-ref.txt` — база фазы для `baseline-renames.php`.
- Каждый item — отдельный коммит (серия) в ветке исполнения; порядок items строго D-P03-01.

## 2 Карта кода (что меняется и кем)

| Файл/каталог (пост-P02) | Что сейчас | Item |
|:--|:--|:--|
| `packages/core/src/**` (336 типов) | слои `Contracts/Data/Enums/Events/Exceptions/Models/Http/Services/Repositories/…` + Reactions pilot с 8 мостами | P03.1 → модули D21 |
| `packages/{forum,poll,attachments,webhooks,broadcasting,presence,search}/src/**` (216) | `Chatom\<Pkg>\<слой>\…` (P02 D-P02-02) | P03.2 |
| `packages/voice/**` | пакет `axiomasoft/chatom-voice`, `Chatom\Voice\`, config `chatom-voice.php`, npm `@axiomasoft/chatom-voice` | P03.2 → `voice-message` |
| `tests/Arch/Support/ArchitectureGateScanner.php` | `IMPLEMENTER_PUBLIC_PREFIXES/CLASSES`, `INTERNAL_CORE_PREFIXES` (слои), `internalCoreImports()` (L3) | P03.1: правило `\Internal\` + `CORE_MODULES` + `moduleLayout()` |
| `tests/Arch/ArchitectureGatesTest.php` | тесты «D24 public reaction FQCNs…», «the pilot moved only Reactions…» (утверждают мосты) | P03.1: удалить, добавить D21-гейт + мутацию |
| `tests/Arch/fixtures/gates/**` | `internal-core/Violation.php` импортирует `Chatom\Repositories\Messages\EloquentMessageRepository` | P03.1: FQCN переписывает `strings`; добавить `module-layout/` |
| `tests/Arch/Support/PublicApiSnapshot.php` | корни `src/{Contracts,Exceptions,Enums}` (+ forum) | P03.1: `moduleRoots()` |
| `tests/Arch/__snapshots__/api-surface.snapshot.php` | golden публичной поверхности (P07 PLAN1) | регенерация в P03.1–P03.4 (`composer test:api-snapshot:update`) |
| `tests/Consumers/Laravel/ExampleSurfaceTest.php` | allow/forbid-списки слоёв | P03.1: правило `\Internal\` |
| `packages/core/tests/Feature/MakePanelCommandTest.php` (после P02.6) | датасет `$import` + интерполяция `use Chatom\\Models\\{$import}` | P03.1: полные FQCN (examples) |
| `tests/Consumers/Docs/claim-manifest.json` | `fixture`-пути к исходникам | P03.1 (`strings` переписывает пути) |
| `phpstan.neon`, `phpstan-baseline.neon` | пути/сообщения с FQCN и `HasChatomPanel` | `strings`/`rename-terms`; guard — `--renames` (D-P03-25) |
| `scripts/phpstan-baseline-guard.php` (P01.1) | сравнение ключей base/head | P03.1: чтение `phpstan-baseline-renames.json` |
| `scripts/docs-claim-gate.php` | `chatomDocsCheckFinding` читает архивный PLAN1 `findings/P11/claim-manifest.md` | P03.4: удалить проверку (D-P03-08), если P02.1 её не удалил |
| `tests/Golden/**` (P01.5) | golden REST/events/PG-schema + `rename-map.json` (пустая) | P03.3/P03.4: только через карту (`golden-map.php` → `golden.php apply-map`) |
| `packages/*/js/**`, `apps/playground/**`, `tests/Arch/__snapshots__/client-surface.snapshot.txt` | TS/Vue/CSS; UI-смысл «panel» в widget/playground | P03.2 (voice), P03.3 (space + `--chatom-spacing-*`), P03.4 |
| `docs/**`, `README.md`, `ROADMAP.md`, `UPGRADING.md`, `packages/*/README.md` | термины, пути, FQCN | тем же item, что и код (docs claim gate) |
| `docs/architecture/{structure,layering-rules,core-boundary}.md` | таблицы каталогов старой раскладки | P03.1 (текст из examples §P03.1-docs) |
| `tests/Arch/GlossaryTest.php`, `tests/Arch/Support/GlossaryScanner.php`, `tests/Arch/glossary-forbidden.json` | нет | P03.5 |

## 3 Предвычисленные факты

Воспроизвести (read-only, хост PHP 8.3 достаточно):
`composer require --working-dir=$SCRATCH/pp nikic/php-parser:^5.4 && PHP_PARSER_AUTOLOAD=$SCRATCH/pp/vendor/autoload.php php $D/scripts/facts.php && php $D/scripts/module-map.php`
→ `facts/{types,xpkg-imports,config-refs}.tsv`, `module-map-p03.csv` (повтор даёт байт-идентичный файл, md5 проверен).
Термины: `php $D/scripts/rename-terms.php rules` (в scratch-копии) → `scan|collide --channel=…` → `facts/term-*.tsv`.

### 3.1 Инвентарь после P02 (`facts/types.tsv`, 557 типов)

core 336 · forum 136 · attachments 29 · webhooks 29 · poll 9 · presence 5 · voice 5 · search 4 · broadcasting 4.
Строится из текущего кода + `move-map-p02.csv` (переводит pre-P02 FQCN в post-P02; `action=new` P02 — из карты).
Межпакетные ссылки после P02 (`facts/xpkg-imports.tsv`, 404): forum→core 225, attachments→core 52, webhooks→core 30,
search→core 22, poll→core 21, broadcasting→core 16, presence→core 14, voice→attachments 6, voice→core 2, forum→attachments 1.
(`core→attachments/webhooks` 15 строк — рёбра, которые P02.3/P02.4 убирают; в exposure не учитываются.)

### 3.2 Карта модулей (`module-map-p03.csv`, нормативный алгоритм `scripts/module-map.php`)

Формат строк — формат `relayout.php`: `item,action,old_fqcn,new_fqcn,new_package,note`; `action ∈ {move, move+rename, merge, keep}`.
Итог: P03.1 — 297 move, 8 merge, 31 keep; P03.2 — 181 move, 2 move+rename (voice), 36 keep.

Алгоритм размещения (D-P03-03):
1. **Модуль** — первое совпадение `CORE_MODULES` (regex по FQCN без `Chatom\`); companions: forum — под-модули
   `Moderation|ReadState|Subscriptions|Topics|Votes|Ranking|Search|Taxonomy` (сегмент после слоя), остальные пакеты —
   один модуль = корень пакета.
2. **Вид** — exception → `Exceptions`; enum → `Enums`; interface → `Contracts`; доменное событие → `Events`;
   DTO (`Data\…`, `Operations\*Result|*Context`, `*Definition`, `DoctorFinding|DoctorReport|CapabilityDiagnostic`,
   `ScopeIdentity|RestoredScope`, `ReceiptIntent|ReceiptCompletion`, outbox DTO) → `Data`; иначе слой: `Models[\Concerns]`,
   `Persistence` (репозитории, `ConnectionOperationReceiptStore`), `Http\{Controllers,Requests,Resources,Middleware,Contract,Resolvers}`,
   `Jobs`, `Console`, `Policies`, `Pipeline`, `Actions`, `Listeners`, `Schema`, `Drivers`, `Probes`, `Handlers`, `Repair`, иначе `Services`.
   Слой, одноимённый модулю, схлопывается (`Http\Http\Controllers` → `Http\Controllers`; `Schema\Internal\Schema\X` → `Schema\Internal\Services\X`).
3. **Exposure** — тип слоя, на который ссылается другой пакет (кроме core→companion), конфиг/стаб своего пакета (модели — любой конфиг),
   импорт из `examples/**`, или `CONSUMER_REGISTERED` (`ChatPanelProvider`, `DefaultChatPanel`, `ForumPanelProvider`), **не** уходит в
   `Internal`: слоевой — `<Module>\<Layer>\X`, сервисный — `<Module>\X`; пометка `exposed (public until P04.4 verdict)`.
   Остальные — `<Module>\Internal\<Layer>\X`.
4. Не двигаются: корневые типы (`ChatomServiceProvider`, `Chatom`, `ChatManager`, `Facades\Chatom`, провайдеры/`*Config` companions),
   `Plugins\*` и `<Pkg>\Legacy\*` (швы P02, удаляются P04–PLAN3.P08), `<Pkg>\Testing\*`.
5. Мосты Reactions pilot (8) — `merge`: ссылки на мост → на новый FQCN пилотного класса, файл моста удаляется.
6. voice → voice-message (D23): корень `Chatom\VoiceMessage\`, `new_package=voice-message`; `VoiceServiceProvider → VoiceMessageServiceProvider`,
   `VoiceData → VoiceMessageData` (`move+rename`).
7. Коллизия целевого FQCN или тип без правила → генератор `exit 1` (`COLLISION`/`NO MODULE RULE`).

Закрытый список модулей core (D22/D-P03-04), 31 первый сегмент (`=`):

| Модуль | Типов | Публичных (вне Internal) | из них exposed | Модуль | Типов | Публичных | exposed |
|:--|--:|--:|--:|:--|--:|--:|--:|
| Actors | 6 | 3 | 1 | Notifications | 3 | 2 | 0 |
| Agents | 2 | 2 | 0 | Operations | 21 | 14 | 1 |
| Audit | 6 | 5 | 2 | Outbox | 9 | 8 | 2 |
| Authorization | 6 | 4 | 3 | Pins | 12 | 8 | 1 |
| Capabilities | 6 | 4 | 1 | Plugins | 8 | 8 | 0 |
| Channels | 24 | 17 | 3 | Reactions | 22 | 12 | 1 |
| Configuration | 5 | 3 | 1 | ReadState | 6 | 4 | 1 |
| Diagnostics | 7 | 3 | 0 | Realtime | 9 | 5 | 0 |
| Documents | 25 | 15 | 2 | Repair | 16 | 5 | 0 |
| Errors | 3 | 2 | 0 | Schema | 7 | 6 | 5 |
| Events | 6 | 5 | 2 | Spaces | 20 | 14 | 7 |
| Facades | 1 | 1 | 0 | Storage | 4 | 3 | 0 |
| Http | 14 | 4 | 4 | Support | 2 | 1 | 1 |
| Internal | 2 | 0 | 0 | Telemetry | 10 | 7 | 2 |
| Members | 12 | 10 | 1 | Mentions | 6 | 2 | 1 |
| Messages | 53 | 39 | 17 | (root) | 3 | 3 | — |

Ключевые решения таблицы: presence/typing и broadcast-контракты — `Realtime` (сегменты `Presence`, `Search`, `Attachments`
зарезервированы companions, D22); `SearchDriver` — `Messages`; `StorageDriver` — `Storage`; `PushDriver` — `Notifications`;
`EventEnvelope`/семейства — `Events`; `ChatomException`/`ErrorCode`/`ErrorRegistry` — `Errors`; send-pipeline и все pipes — `Messages`
(P06 перепроектирует); ребилдеры — `Repair`; `InstallCommand`/`PruneCommand` — корневой `Internal\Console`.
Companions: forum 134 move (+ под-модули), attachments 13, webhooks 18, poll 5, presence 4, search 3, broadcasting 3, voice-message 5.

### 3.3 Ожидаемая дельта api-surface snapshot (P03.1)

После `moduleRoots()` + регенерации: множества ключей `contracts|exceptions|enums` = прежние (переименованные по карте) **плюс ровно 8**
типов, ставших видимыми (раньше лежали вне `src/{Contracts,Exceptions,Enums}`): `Capabilities\Enums\Capability`,
`Capabilities\Enums\CapabilityState`, `Events\Enums\EventAudience`, `Events\Enums\EventKind`, `Events\Exceptions\UnknownEventException`,
`Outbox\Contracts\OutboundEventSink`, `Outbox\Contracts\OutboxConsumer`, `Outbox\Enums\OutboxEvent` (все `Chatom\…`).
Dry run (без P02-типов): exceptions 38→39, enums 30→34, contracts 31→31, остальные секции без изменений по числу.
P03.2: forum-enums переименованы, число то же. P03.3/P03.4: только переименования ключей.

### 3.4 Правила переименования (`rename-rules-p03.csv`, baseline D23/D31; порядок строк = порядок применения)

| id | match | from → to | каналы | item |
|:--|:--|:--|:--|:--|
| V01 | exact | `chatom.voice` → `chatom.voice-message` | php js docs | P03.2 |
| V02 | exact | `chatom-voice` → `chatom-voice-message` (Composer/npm/config/CSS-блок) | php js docs | P03.2 |
| V03/V04 | literal | `chatom-voice__`/`chatom-voice--` → `chatom-voice-message__`/`--` | js docs | P03.2 |
| V05 | exact | `packages/voice` → `packages/voice-message` | php js docs | P03.2 |
| V06/V07 | literal | `Chatom\\Voice\\`/`Chatom\Voice\` → `…VoiceMessage…` (namespace-префиксы) | php docs | P03.2 |
| V08 | exact | `VoiceRenderer` → `VoiceMessageRenderer` | js docs | P03.2 |
| V09/V10 | exact | `VoiceServiceProvider`/`VoiceData` → `VoiceMessage…` (docs; PHP — relayout) | docs | P03.2 |
| V11 | exact | `features/voice` → `features/voice-message` | js docs | P03.2 |
| C01 | literal | `--chatom-space-` → `--chatom-spacing-` (D-P03-09) | js docs | P03.3 |
| S01 | exact | `panel_id` → `space` | php js docs | P03.3 |
| S02 | term | `Panel` → `Space` (все формы: `Panel/panel/PANEL`, подстрока) | php js docs | P03.3 |
| A01 | term | `Chatable` → `Actor` | php js docs | P03.4 |
| A02 | term | `ChatAgent` → `Agent` | php js docs | P03.4 |
| A03 | term | `UserResolver` → `ActorProvider` | php js docs | P03.4 |
| M01 | term | `Participant` → `Member` | php js docs | P03.4 |
| O01 | term | `OperationReceipt` → `IdempotencyReceipt` | php js docs | P03.4 |
| X01 | regex | `chatom\.extensions(?!\.actions)` → `chatom.nodes` | php docs | P03.4 |
| X02 | literal | `'extensions'` → `'nodes'` только в `chatom.php`, `ConfigurationCompiler.php`, `MakeExtensionCommand.php` (пост-P03.1 пути) | php | P03.4 |

Формы `term` (из слов Studly): Studly, camel, snake, kebab, UPPER_SNAKE, «lower words», «Capitalized words»; длинные первыми.
`exact` не соседствует с `[A-Za-z0-9_-]`. Каналы (`rename-terms.php channelFiles`): **js** — `*.ts|tsx|vue|css|mjs|cjs|js`,
любые `package.json`/`tsconfig*.json`, `packages/*/js/**`, `apps/**`, client-surface snapshot; **docs** — прочие `*.md`;
**php** — всё остальное. Исключены: `plans/ audits/ planning/ .claude/ art/ storage/ tests/Golden/`, `CHANGELOG.md`, lock-файлы, бинарные.
Строки glossary v1 сверх baseline: `rename-terms.php rules` добавляет их как `G01…` из `$A/../P00/rename-map-glossary.csv`
(канал по `surface`: `ts-*`/`npm` → js, прочие → php; docs — всегда; `match` = колонка `rule` P00.5); строка, противоречащая
baseline (тот же `from`, другой `to`), → `CONFLICT`, exit 1.

### 3.5 Вхождения (pre-P02, `facts/term-scan-*.tsv`: `id, regex, file, count, path-hit`)

| Канал | S02 | A01 | A03 | M01 | O01 | S01 | X01 | V* | C01 |
|:--|--:|--:|--:|--:|--:|--:|--:|--:|--:|
| php | 7366 | 704 | 173 | 108 | 97 | 19 | 40 | 92 | — |
| js | 312 | — | — | — | — | — | — | 81 | 168 |
| docs | 1035 | 109 | 51 | 53 | 3 | — | 9 | 27 | — |

Dry run A (php+docs, S01…X02): 525+50 файлов, 77+1 путей переименовано, suite зелёный кроме известных (§4 P03.3).

### 3.6 Исключения не-доменного смысла (`term-exceptions-p03.tsv`, D-P03-10)

«panel» в смысле UI (не Space) — 16 строк: widget-окно (`ChatLauncher.vue`, `ChatWindow.vue` (`panelRef→windowRef`), `ChatomWidget.vue`,
`PopupShell.vue`, `useFocusTrap.ts`, `widget.test.ts`, widget `config.ts` «Panel heading») → **Window**; «thread panel» (registry vue/react),
demo-панели playground → **Pane**; `forum-demo__panel` CSS → **Card**; e2e-переменная диалога → **Widget** (не `window`, D-P03-10);
`ROADMAP.md` «admin / dashboard panel» → **Console**. Пути — пост-P02 (`packages/core/js/…`, `apps/playground/…`, P02 §3.11).
Все остальные «panel» (PHP, docs, client/forum JS) — доменные (проверено: `git grep` UI-фраз по всему репо).

### 3.7 Коллизии

- Уровень области (`collide-scope.php`: методы/свойства/константы/кейсы класса; параметры+переменные функции) — **0**
  (негативный контроль: `$chatable`+`$actor` и `panelId()`+`spaceId()` → 2, exit 1).
- Уровень слов (`term-collide-*.tsv`) — только безвредные: `Actor/ACTOR/member/members/memberModel/Agent/space` существуют в других
  областях; `panel` и `panel_id` оба → `space`, но ни один массив/файл не содержит оба ключа (проверено); js `space` = CSS-токены
  (снимаются C01), `Space` в `ChatLauncher.vue` = исключение.
- Существующее не-доменное «space» после переименования: `'space' => [...]` (метки датасетов «пробел» в двух тестах), «Team space»
  (проза `ChannelTypePresets`) — допустимо (glossary-гейт запрещает старые имена, а не новые).

### 3.8 Гейты, которые меняются (dry run B, классы F1–F7 — `facts/dryrun-P03.md`)

F1 глубинно-относительные пути (`__DIR__."/../…"`, `dirname(__DIR__, N)`) — чинит `relayout.php relocate`; F2 пути исходников в тексте
(claim-manifest, `phpstan.neon`) — `relayout.php strings`; F3 корни snapshot — `moduleRoots()`; F4 тесты мостов — замена на D21-гейт;
F5 L3-префиксы — правило `\Internal\`; F6 allowlist примера — правило `\Internal\`; F7 интерполированный FQCN в `MakePanelCommandTest`.

## 4 Runbooks и failure playbooks

Общие правила: каждый шаг «команда → ожидание»; расхождение — по playbook; «стоп» = остановить item, записать в Completion Notes
факт + команду воспроизведения, эскалировать владельцу (не импровизировать). Перед каждым item: `git status` чистый; после —
Validation item целиком.

### P03.1 — модульная раскладка core

0. `mkdir -p $A && git rev-parse HEAD > $A/base-ref.txt`.
1. Регенерация карты на реальном пост-P02 дереве:
   `$PHP84 php -r 'require "vendor/autoload.php"; var_dump(class_exists(PhpParser\ParserFactory::class));'` → `true` (иначе P02 §1).
   `P03_FACTS_OUT=var/p03/facts $PHP84 php $D/scripts/facts.php` → `types=<N> …` (эталон 557);
   `P03_FACTS_DIR=var/p03/facts P03_MODULE_MAP_OUT=$A/module-map.csv $PHP84 php $D/scripts/module-map.php` → счётчики.
   `diff <(cut -d, -f1-5 $D/module-map-p03.csv | sort) <(cut -d, -f1-5 $A/module-map.csv | sort)`:
   - пусто → ОК;
   - отличаются строки типов, добавленных/удалённых P01/P02 по их Known Deviations → ОК, перечислить в Completion Notes;
   - строка существующего типа сменила `new_fqcn` (другая exposure-картина) → ОК (алгоритм нормативен, D-P03-02), перечислить;
   - `NO MODULE RULE` / `COLLISION` → **стоп** (нужна правка правил дизайном).
2. `P=$D/scripts/relayout.php`; `$PHP84 php $P imports --item=P03.1` (dry run: 54 файла) →
   `$PHP84 php $P rector --item=P03.1 && $PHP84 vendor/bin/rector process --config=var/p03/rector-P03.1.php` (≈297 переименований, ≈600 файлов) →
   `$PHP84 php $P relocate --item=P03.1` (≈289 `relocate` + 8 `merge`) → `$PHP84 php $P strings --item=P03.1` → `$PHP84 php $P verify --item=P03.1` → exit 0.
3. `$PHP84 composer update 'axiomasoft/*' --no-interaction && $PHP84 composer dump-autoload`; `git ls-files -m -o --exclude-standard '*.php' | xargs -n1 $PHP84 php -l` → без ошибок.
4. Правки гейтов/тестов строго по `examples.md §P03.1-*`: scanner (`CORE_MODULES`, `CORE_ROOT_FILES`, `INTERNAL_SEGMENT`, `moduleLayout()`, L3),
   `ArchitectureGatesTest` (−2 теста, +2), фикстуры `module-layout/`, `PublicApiSnapshot::moduleRoots()`, `ExampleSurfaceTest`,
   `MakePanelCommandTest` (датасет), `phpstan-baseline-guard.php` (`--renames`), docs/architecture.
5. `$PHP84 composer test:api-snapshot:update && $PHP84 composer generate:api-reference`; дельта snapshot — команда `examples.md §P03.1-snapshot-delta` → ровно 8 добавленных, 0 пропавших.
6. `$PHP84 php $D/scripts/baseline-renames.php --base=$(cat $A/base-ref.txt) --items=P03.1` → `phpstan-baseline-renames.json`;
   `$PHP84 composer analyse && $PHP84 php scripts/phpstan-baseline-guard.php` → 0.
7. `$PHP84 vendor/bin/pint` (затем `composer lint:check` чистый), `$PHP84 composer check`, `$PHP84 composer test:packages`, `$PHP84 composer test:golden`
   (golden P03.1 не меняется: FQCN не в выходах), `php scripts/docs-claim-gate.php` → OK.

Playbook P03.1:
- `verify` LEFTOVER в `*.php` → строка, которую Rector/strings не видят (интерполяция, конкатенация `'Chatom\\'.$x`) → правка по месту на новый FQCN из `$A/module-map.csv`; каждая — строкой в Completion Notes.
- `php -l` «Cannot use … because the name is already in use» → файл импортировал и мост, и пилот одним alias → удалить дубликат `use` (оставить один).
- Тест падает `File does not exist …/stubs/…` или `…/resources/contracts…` → F1: сверить `__DIR__`/`dirname` в перемещённом файле; относительный путь должен указывать туда же, что до переноса → поправить; если таких > 3 — **стоп** (инструмент не сработал).
- D21-гейт перечисляет файлы вне модулей → каждый должен быть строкой карты: если тип есть в `$A/module-map.csv` → relocate не прошёл (перезапустить `relocate`); если нет → **стоп**.
- Snapshot-дельта ≠ §3.3 → тип попал не в тот вид (Contracts/Enums/Exceptions) — сверить строку карты; расхождение с картой → **стоп**.
- Pest `DatasetMissing`/`Class not found` массово → `composer dump-autoload`; при общем `vendor` между worktree — свой `composer install`.
- Случайный `EnumsTest`/voice-probe «waveform output exceeded its byte limit» (dry run, random order) → повторить файл; если повторяется на baseline с тем же `--random-order-seed` — pre-existing flake, записать.

### P03.2 — модульная раскладка companions + voice → voice-message

1. `git mv packages/voice packages/voice-message`; в корневом `composer.json` путь-репо `packages/*` не меняется; `$PHP84 composer update 'axiomasoft/*'`
   (vendor-ссылка на новый каталог; PSR-4 пока `Chatom\Voice\`); `$NODE24 pnpm install` (workspace найдёт каталог).
2. relayout как P03.1 с `--item=P03.2` (forum 134, attachments 13, webhooks 18, poll 5, presence 4, search 3, broadcasting 3, voice-message 5).
3. `R=$D/scripts/rename-terms.php`; `$PHP84 php $R rules` (→ `$A/rename-rules.csv`; при наличии P00.5 карты — `+N glossary rows`; `CONFLICT` → **стоп**, дефект P00);
   для канала `c` в `php js docs`: `$PHP84 php $R apply --channel=$c --ids=V01,V02,V03,V04,V05,V06,V07,V08,V09,V10,V11` → `paths` → `verify` (exit 0).
4. `$PHP84 composer update 'axiomasoft/*'` (имя `axiomasoft/chatom-voice-message`, PSR-4 `Chatom\VoiceMessage\`); `$NODE24 pnpm install`.
5. Регенерация snapshot/reference (forum enums переименованы — число то же), `baseline-renames.php --items=P03.1,P03.2 --ids=V01,…,V11`, `composer check`, `test:packages`, `test:golden`,
   `$NODE24 pnpm -r typecheck && $NODE24 pnpm -r test && $NODE24 pnpm -r build`; `CHATOM_UPDATE_CLIENT_SURFACE` не нужен (voice не в client-surface) — тест должен пройти без обновления.

Playbook P03.2: `relocate` «target … is outside package root» → строка voice с неверным `new_package` → **стоп**; `pnpm` «No projects matched» → `pnpm-workspace.yaml` (`packages/*`) — каталог переименован, workspace-зависимость `@axiomasoft/chatom-voice` в `apps/playground/package.json` переименована V02; если осталась — `verify --channel=js` покажет; composer «package not found axiomasoft/chatom-voice» → остался старый require в корне/`full` → `verify --channel=php --ids=V02` → исправить через `apply`.

### P03.3 — Space (panel → space) во всех каналах

1. `git rev-parse HEAD > var/p03/P03.3-start`; `$PHP84 php $R rules`; `$PHP84 php $D/scripts/collide-scope.php --ids=S01,S02` → `0 collisions` (иначе **стоп** с выводом).
2. Golden: `$PHP84 php $D/scripts/golden-map.php --ids=S01,S02` → `rename-map entries: N`; `$PHP84 php scripts/golden.php apply-map && $PHP84 php scripts/golden.php check-map` → exit 0.
3. Для `c` в `js php docs` (js первым — C01 до S02): `apply --channel=$c --ids=C01,S01,S02` (C01 только js/docs) → `paths` → `verify` (exit 0).
   Эталон dry run: php 525 файлов/77 путей, docs 50/1 (`docs/concepts/panels.md → spaces.md`), js 49 файлов.
4. `$PHP84 composer dump-autoload`; регенерация snapshot/reference; `baseline-renames.php --items=P03.1,P03.2 --ids=V01,…,V11,C01,S01,S02`.
5. `$PHP84 composer check`, `test:packages`, `test:golden`, `php scripts/docs-claim-gate.php`;
   `$NODE24 pnpm -r typecheck && $NODE24 pnpm -r test && $NODE24 pnpm -r build` (**VERIFY-AT-EXEC**: JS не прогонялся при дизайне) —
   client-surface тест должен пройти без обновления (snapshot переименован текстом); если падает только порядком строк → `CHATOM_UPDATE_CLIENT_SURFACE=1 $NODE24 pnpm --filter @axiomasoft/chatom test` и diff = перестановки.
6. Независимое ревью (full).

Playbook P03.3: RouteNotFound/`chatom.<x>` → правило задело имя маршрута (dry run: X01) → проверить `git diff -- '*routes*'` и OpenAPI `operationId`: имена маршрутов меняются только если содержат термин (`panel`); иначе **стоп**. UI-строка стала «space» (`git diff | grep -iE "widget space|thread space|spaceRef|space heading"`) → не хватает строки исключения → для baseline-правил (C01/S01/S02) это **стоп**: таблица исключений — артефакт дизайна, пропуск вхождения = дефект дизайна. `golden check-map` мёртвая запись → запись карты не встретилась → удалить эту запись (карта строится генератором; мёртвая = golden не содержит строку) и повторить `check-map`.

### P03.4 — прочие термины D23/D31 + glossary v1

1. `$PHP84 php $R rules` → `G##` строки из P00.5 (0…N). `$PHP84 php $D/scripts/collide-scope.php --ids=A01,A02,A03,M01,O01,X01,<G##>` → 0.
2. Docs claim gate: если в `scripts/docs-claim-gate.php` есть `chatomDocsCheckFinding` (читает `plans/archive/…/claim-manifest.md`) — удалить функцию и её вызов (examples §P03.4-claim-gate); архив плана не правится.
3. Golden: `golden-map.php --ids=A01,A02,A03,M01,O01,X01[,G##]` → `apply-map` → `check-map`.
4. Каналы `js php docs`: `apply --ids=A01,A02,A03,M01,O01,X01,X02[,G##]` → `paths` → `verify`.
5. Как P03.3 шаги 4–6 (+ `--ids` накопительно в `baseline-renames.php`).

Playbook P03.4: `G##` c не-доменными вхождениями (тест/ревью показывает смысловую порчу) → D-P03-20: добавить строку в `$A/term-exceptions-extra.tsv`
(`rule path contains from to reason`, reason цитирует поле «Не является» glossary) и `P03_EXCEPTIONS` = объединение; для baseline-правил такой случай — **стоп**.
`InvalidConfigurationException: Unknown chatom core config key [nodes]` → X02 не применился к `ConfigurationCompiler` (путь scope) → сверить путь файла после P03.1 и повторить `apply --ids=X02`.

### P03.5 — glossary-гейт

1. `python3 $D/scripts/glossary-gate-data.py` → `tests/Arch/glossary-forbidden.json`; `--check` → exit 0.
2. Сканер/тест по `examples.md §P03.5`; фикстура `tests/Arch/fixtures/glossary/Violation.php` (содержит `PanelRegistry`, `chatable`).
3. `$PHP84 vendor/bin/pest tests/Arch/GlossaryTest.php` → зелёный (live 0 нарушений; мутация — ровно ожидаемые хиты).
4. Нарушение на live-дереве: запрещённый синоним glossary (`GL##`) с вхождениями → D-P03-20 (переименовать в термин glossary через правило `G`), не allowlist.
5. `bash scripts/test-quality-sensitivity.sh` → секция `GATE-GLOSSARY` (examples) краснеет на мутации.

### P03.6 — reconciliation

1. `for c in php js docs; do $PHP84 php $R verify --channel=$c; done` (все правила) → exit 0.
2. `$PHP84 php $D/scripts/fqcn-final.php` → `rows=557±Δ missing_or_stale=0`, пишет `$A/fqcn-final.tsv`.
3. Покрытие P00.5: `$A/rename-coverage.tsv` = для каждой строки `rename-map-glossary.csv` — id правила (`rules`) и item; строк без правила = 0 (examples §P03.6).
4. `rm phpstan-baseline-renames.json` **не** делать (D-P03-25); `grep -c . phpstan-baseline-renames.json` > 0 допустимо.
5. Полный прогон фазы: `composer check`, `test:packages`, `test:golden`, docs claim gate, `pnpm -r …`, glossary-гейт, ownership-гейт.

## 5 Решения дизайна

| ID | Развилка | Решение |
|:--|:--|:--|
| D-P03-01 | Порядок | P03.1 → P03.2 → P03.3 → P03.4 → P03.5 → P03.6 (перемещения при старых именах, затем термины; гейт после всех переименований) |
| D-P03-02 | Норматив карты модулей | Нормативен **алгоритм** `module-map.php`; `module-map-p03.csv` — его вывод при дизайне (эталон для P00.5 и сверки); исполнитель регенерирует на пост-P02 дереве в `$A/module-map.csv` и фиксирует diff |
| D-P03-03 | Размещение | §3.2 (модуль → вид → exposure); exposed-типы вне `Internal` до вердикта P04.4 |
| D-P03-04 | Модули core | закрытый список 31 (§3.2) = `ArchitectureGateScanner::CORE_MODULES`; новый модуль — только через D# и правку генератора |
| D-P03-05 | Reactions pilot | 8 мостов удаляются (`merge`); `final` пилотных классов не восстанавливается (форма API — P04.2) |
| D-P03-06 | Швы P02 | `Plugins\Legacy\*`, `<Pkg>\Legacy\*`, `Plugins\LegacyRegistration`, `<Pkg>\Testing\*` не перемещаются; переименования терминов к ним применяются (`PanelSchemaContributor → SpaceSchemaContributor`) |
| D-P03-07 | Механизм переименований | `rename-terms.php` (текст, формы регистра, каналы) вместо Rector/ts-morph (E1/E2); термин закрывается во **всех** каналах в одном item (docs claim gate связывает docs и PHP) |
| D-P03-08 | Docs claim gate ↔ архив PLAN1 | `chatomDocsCheckFinding` (сверка с `plans/archive/…/P11/claim-manifest.md`) удаляется в P03.4: архив плана неизменяем и не может быть продуктовым гейтом; источник истины — `tests/Consumers/Docs/claim-manifest.json` |
| D-P03-09 | CSS-токены отступов | `--chatom-space-N` → `--chatom-spacing-N` (публичная тема; «space» остаётся только доменным термином) |
| D-P03-10 | UI-смысл «panel» | Window/Pane/Card/Widget/Console по `term-exceptions-p03.tsv`; e2e-переменная — `widget` (не `window`) |
| D-P03-11 | voice → voice-message | порядок: `git mv` каталога → relayout → V-правила → composer/pnpm; `AttachmentType::Voice` и `voice.*`-ключи медиа не трогаются (вид вложения, не пакет) |
| D-P03-12 | `panel_id` | колонка/ключ → `space` (D23 «единое имя»); PHP-идентификатор `panelId` → `spaceId`; wire `panel`/`?panel=` → `space` |
| D-P03-13 | Имя маршрута `chatom.extensions.actions` | не меняется baseline-правилами; меняет только строка glossary (G##), если она есть |
| D-P03-14 | Миграции | имена файлов с термином переименовываются (`paths`), DDL не меняется; журнал миграций разойдётся — допустимо (D16, P07 сквош) |
| D-P03-15 | Данные glossary-гейта | продуктовый `tests/Arch/glossary-forbidden.json`, генерируется плановым скриптом; продуктовые тесты не читают каталог плана |
| D-P03-16 | L3 | правило «импорт core-типа с сегментом `\Internal\`»; `IMPLEMENTER_PUBLIC_*`/`INTERNAL_CORE_PREFIXES` удаляются; + D21-гейт раскладки |
| D-P03-17 | Snapshot | `moduleRoots()`; ожидаемая дельта §3.3 |
| D-P03-18 | Пример Laravel | `ExampleSurfaceTest`: запрещён только `\Internal\`; импорты примера — источник exposure |
| D-P03-19 | Строки glossary сверх baseline | применяются тем же инструментом (`G##`); конфликт с baseline → `CONFLICT`, стоп (дефект P00) |
| D-P03-20 | Не-доменные вхождения / синонимы без правила | G-правила: строка `$A/term-exceptions-extra.tsv` с reason из «Не является»; синоним glossary с вхождениями и без правила → правило `G` «синоним → термин записи»; allowlist гейта не используется |
| D-P03-21 | Golden | только `golden-map.php` + `golden.php apply-map/check-map` в P03.3/P03.4 (уточняет фразу P01.5 «P03.6 заполняет»); `tests/Golden/**` исключён из каналов |
| D-P03-22 | Composer/vendor | после перемещений/PSR-4 — `composer update 'axiomasoft/*'` + `dump-autoload`; vendor на worktree свой |
| D-P03-23 | Дубли коротких имён | D21-гейт запрещает, кроме пары `Chatom` (фасад/корневой класс) |
| D-P03-24 | Тексты последующих фаз | не переписываются; дизайн P04+ использует `module-map-p03.csv` + правила (до исполнения) и `$A/fqcn-final.tsv` (после P03.6) |
| D-P03-25 | PHPStan baseline guard | guard переводит ключи base через `phpstan-baseline-renames.json` (генерирует `baseline-renames.php`, накопительно); файл остаётся до PLAN3.P12.1 (перегенерация baseline), CI без изменений |
| D-P03-26 | Маршрут items | B03-A = P03.1+P03.2 (implementation/medium, plan-exec, light); P03.3 и P03.4 — solo implementation/high, manual, **full** (схема/wire/TS-имена); B03-D = P03.5+P03.6 (implementation/medium, plan-exec, light) |

Находки дизайна (вне P03): F-P03-01 — `git grep -F` + `\E` → `verify` P02-инструмента давал ложное «чисто»; исправлено в
`artifacts/P02-design/scripts/move-classes.php` (PHP-скан), P02 перефинализирована. F-P03-02 — docs claim gate зависит от архива
PLAN1 (D-P03-08). F-P03-03 — `MakePanelCommandTest` строит FQCN интерполяцией (P02 §3.3 уже отмечал) — P03.1 переводит датасет на полные FQCN.

## 6 Для последующих фаз

- P04.1/P04.4: exposed-типы (`note` карты) — вход инвентаря вердиктов SPI/API; `Internal` уже отделён по пути.
- P05: config-ключ `chatom.nodes` (X01/X02) и `chatom.spaces`/`default_space` — имена, на которых строятся typed sections.
- P07: `PanelTablesBuilder` к P07 называется `SpaceTablesBuilder` (`Schema\`), шов `SpaceSchemaContributor`.
- PLAN3.P08.9: `Agents\Contracts\Agent` (бывш. `ChatAgent`), `Actors\Contracts\ActorProvider` (бывш. `UserResolver`), `Actors\Contracts\Actor` (бывш. `Chatable`).
- PLAN3.P13: `docs/concepts/spaces.md` (бывш. `panels.md`); glossary переносится в docs — пересобрать `glossary-forbidden.json` из нового источника.
