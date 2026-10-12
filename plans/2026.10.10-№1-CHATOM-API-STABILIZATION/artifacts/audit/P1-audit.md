# Аудит фазы P1 — PLAN4 (2026.10.10-№1-CHATOM-API-STABILIZATION)

Аудитор: claude-code/claude-opus-5-5, режим только чтение, 2026-10-12. HEAD аудита: `f0a99cea` (main, чистое дерево).
Отчёты исполнителя считались гипотезой: каждое «сделано» сверено с кодом, тестом или логом; свои прогоны — §4.

## 1. Вердикт

**P1 ГОДНА КАК ОСНОВА ПОСЛЕ УСТРАНЕНИЯ 0 blocker / 4 major.**

- Блокеров нет. Находка codex r7 «blocker» (`getKeyName`) подтверждена в коде, но к требованиям P1 не относится:
  `knowledge/design-detail#operation-barriers` прямо говорит, что барьер — не sandbox для доверенного PHP. Это дыра
  minor, исправляется в одну строку (F6).
- Ядро P1 подтверждено кодом и тестами на HEAD: барьер нормализации (23/23), arch-gate видимости (212/212 Arch),
  PHPStan чистый, golden-диффы только 403→404, F08/F22/F23 остаются known-red.
- Три major по существу. (1) Core Reauthorize и replay решают по membership/visibility обычным чтением. Во внешней
  транзакции MySQL REPEATABLE READ это нарушает инвариант O1.5(3). Forum этот случай уже закрыл, а core — нет.
  (2) Финальные MySQL-фиксы P1.5 на MySQL не запускались ни разу. (3) Proof node-action пустой, хотя рабочая
  фикстура в репозитории есть.
- Четвёртый major — процесс. Журнала `log.jsonl` у плана нет, а в P2 нет ни одной ссылки на перенесённое.
  Всё отложенное живёт только в свободном тексте `P1.5.result.pending` и `inventory.md` §7. Это нарушает правило
  фазы «не переносится молча».
- Статус `done_with_deviations` у P1.5 по существу означает «частично»: на итоговом HEAD открыты 4 major от codex r6,
  а GREEN от codex не было.

## 2. Трассировка требований (A)

Статусы: В — выполнено, ВИ — выполнено иначе, Ч — частично, Н — не выполнено, НП — не проверяемо.

### P1.1 Frozen identities (O1.1; D13, D14, D17)

| Требование | Где | Чем доказано | Статус |
|:--|:--|:--|:--|
| Fixtures по разделам (commands…npm) + morph | `tests/Fixtures/Identities/*.json` (9 файлов) | FrozenIdentitiesTest:16 | В |
| Экстрактор | `tests/Arch/Support/IdentityExtractor.php` | тот же тест | В |
| Negative control | FrozenIdentitiesTest:37 | Arch 212 passed (мой прогон) | В |
| Morph inventory, запрет FQCN | FrozenIdentitiesTest:72; D17 — хранимый FQCN возможен, фикс в P2 | D17 accepted | ВИ (перенос по D#, корректно) |
| V2 `composer test:arch` | evidence V2 exit=255 (OOM 128M) | V2-memory-1G.log; мой прогон Arch с 2G — зелёный | Ч (команда плана красная в окружении по умолчанию, F11) |
| Сверх плана | `tests/Arch/glossary-forbidden.json` | — | обосновано в deviations |

### P1.2 Populated baseline, installed inventory (O1.2, O1.3; D4, D13)

| Требование | Где | Чем доказано | Статус |
|:--|:--|:--|:--|
| Populated fixture: 2 spaces, одинаковые bigint id, prefix/table map, retired ledger | `tests/Fixtures/Schema/Populated/*` | PopulatedBaselineTest:51 | В |
| No-op reinstall: rows/DDL/journal/wrappers без изменений | PopulatedBaselineTest:67, 109 (чувствительность) | evidence V1–V5, 5 профилей | В |
| DDL == step output | PopulatedBaselineTest:91 | V1–V5 | В |
| Doctor-доказуемые определения | PopulatedBaselineTest:97 | skip на sqlite, pg18, mysql9.7 (с причиной) | Ч (2 из 4 серверных профилей; skip разрешён правилом) |
| Inventory из journal | InstalledInventoryTest:24, 49, 61 | V1–V5 | В |
| logical-ownership + arch | `tests/Arch/LogicalOwnershipTest.php` | Arch 212 passed | В |
| Prod-код не менялся | дифф 3e7acbe0 | git | В |

### P1.3 Thread semantics (O1.4; D7, D16)

| Требование | Где | Чем доказано | Статус |
|:--|:--|:--|:--|
| `thread_root_id` из validated parent | PersistMessage.php:39,81; ValidateReferences.php:50–72 | ThreadSemanticsTest | ВИ: root передаётся полем команды `SendMessageInput::threadRootId`, а не fact. Дыру «decoy root» закрыл `core.validate-final-references` в P1.4 (NormalizationBarrierTest:291) |
| `threads_disabled` | ValidateReferences.php:52–53 | ThreadSemanticsTest | В |
| Edit не меняет parent/root | PersistMessageEdit (guard, сверх task_files) | ThreadSemanticsTest | В |
| PRJ-THREAD-ROOT + ThreadRootRebuilder (D16) | ProjectionCode.php:26; ChatomServiceProvider.php:454 | ThreadRootRebuilderTest | В |
| Soft-deleted ancestor | ValidateReferences.php:83 (findWithTrashed) | ThreadSemanticsTest | В |
| docs/operations/recovery.md | :39, :44 | — | В |
| Doctor-счёт незаполненных roots | нет; источник — dry-run manifest | deviation | ВИ (по guidance допустимо) |

### P1.4 Барьер нормализации и Reauthorize (O1.5; D3)

| Требование | Где | Чем доказано | Статус |
|:--|:--|:--|:--|
| replaceCommand: identity (actor, channel, type, receipt, space) | RunningOperation.php:117–148; `identity()` во всех 11 `*Input` | NormalizationBarrierTest:135–223 | В |
| Проверка identity после каждого stage, включая факты | RunningOperation.php:154–169 | NormalizationBarrierTest:166, 186; M16 | В, но без `getKeyName`/`getTable` (F6) |
| Terminal `core.validate-final-*` | CoreOperations.php:85–101, 107, 114 | NormalizationBarrierTest:236–302 | В |
| Compile error: stage после или между final | PipelineCompiler | NormalizationBarrierTest:324, 330 | В |
| `PLUGIN_OPERATION_UNLOCKED` | PipelineCompiler.php:294 | NormalizationBarrierTest:345 | В |
| Forum Reauthorize под lock (10 операций), порядок channel→seat→entity | ForumActorGuard.php:123–176 | ForumReauthorizeRaceTest (pgsql, mysql) | В |
| Гонка revoke/archive → один победитель, без rows/intents/receipts | ForumReauthorizeRaceTest:211–323 | r8 runs: pgsql на HEAD, mysql на 4cdea0ba | В для forum; для core — Ч (F1) |
| Инвариант O1.5(3) для core-операций во внешней транзакции | AuthorizeSender.php:30; MessageReplayGuard.php:44; AuthorizeInteraction.php:32 | теста нет | Н (F1) |
| Evidence на итоговом коде | V1–V6: head `dd5b5f7f`+dirty, до всех 10 fix-коммитов | — | Ч (F4) |

### P1.5 Visibility (O1.6; D7, D18)

| Требование | Где | Чем доказано | Статус |
|:--|:--|:--|:--|
| Единый путь visible?→404 : authorized?→403 | `ResolvesChatomHttp::visible*OrFail`; контроллеры core/forum/search/presence/attachments | VisibilityOracleTest (95 на pgsql), AuthorizationMatrixTest | В |
| 404 байт-в-байт для missing / invisible / чужой space | VisibilityOracleTest | evidence r8 V1, V4 | В |
| D18: единый предикат MessageVisibility | `packages/core/src/Messages/MessageVisibility.php` | MessageVisibilityTest (AST) + allowlist (41 reads, 5 status, 1 decided) | Ч: gate синтаксический, около 30 вызовов allowlisted lookup'ов не проверяются (F9) |
| Withheld не уходит в realtime/outbox | Authorize{MessageUpdate,Reaction,Pin}, NodeActions.php:46 | WithheldEventSurfaceTest | Ч: кейс node action пустой (F3) |
| Role rank, archive/mute под lock | MemberRoleAuthorizationTest (PLAN3); M15 PipelineSafetyMatrixTest:400 | composer test | ВИ: M15 — поздняя смена в той же сессии; двухсессионно только forum и PostgresMembershipTransitionRace |
| Видимость под lock в MySQL RR (replay, resolve-flag, read-mark) | MessageReplayGuard.php:44; CreateTopicReceipts; PersistResolveFlag | теста нет; codex r6 #1–3 открыты | Н (F1) |
| Golden: только 403→404 | 24 файла `tests/Golden/rest` | мой дифф: только status, title, code, type, detail, instance | В |
| CHANGELOG REST break | CHANGELOG.md:51–79 | — | В |
| Ранги и счётчики только по stream() (D18) | ForumTopicResource отдаёт score до rerank | VisibilityMatrixTest:175 пересчитывает до наблюдения | Ч (F7) |
| Существование без oracle (summary item) | ValidateReferences.php:39, 57: reply/parent на withheld id → 201, на missing → 422 | inventory §6 (решение вне D#) | ВИ, вопрос владельцу (Q1) |
| Сверх task_files | около 200 путей (core 37, forum 28, search, presence, attachments, tests/Arch) | D18 и deviations | обосновано D18 |

### P1.6 Webhook egress, F08/F22/F23, бюджеты (O1.7–O1.9; D11, D12)

| Требование | Где | Чем доказано | Статус |
|:--|:--|:--|:--|
| Default `max_redirects` 0 | config chatom-webhooks.php:20 | DeliverWebhookRedirectTest:57 | В |
| 301/302/303 без re-POST | DeliverWebhook.php:240–252 | :67 | В |
| 307/308 только same-origin, без https→http | DeliverWebhook.php:252–258 | :78, :95 | В |
| RFC 3986 resolve | DeliverWebhook.php:323 | :112 | В |
| Egress/DNS pin на каждом hop | DeliverWebhook.php:261–264 | ветка deny не покрыта тестом (F12) | Ч |
| REG-F08/F22/F23 known-red | known-failures.json:114–138 | evidence V3: все три known-red (на 3e7acbe0, pgsql) | В (на HEAD не перепроверено, §4) |
| HotPath baseline | HotPathQueryBudgetTest.php:159 | composer test | В |
| CHANGELOG redirect break | CHANGELOG.md:100 | — | В |

## 3. Findings (по убыванию серьёзности)

### F1 — major — НАРУШЕНИЕ O1.5(3) / D3 «locked admission»; P1.5 «archive/mute под lock»
Core Reauthorize и replay решают по membership и visibility обычным чтением после блокировки канала:
- `packages/core/src/Messages/Internal/Pipeline/AuthorizeSender.php:30` → `SenderAuthorization::memberOf` → plain
  `ChannelRepository::memberOf`;
- `packages/core/src/Operations/Internal/Services/MessageReplayGuard.php:44`;
- `packages/core/src/Documents/Internal/Pipeline/AuthorizeInteraction.php:32`;
- forum: `CreateTopicReceipts` (проверка view при replay), `PersistResolveFlag` (`flaggedPostIn` — plain lookup поста).

Сценарий. Хост вызывает `Chatom::messages()->send()` внутри своей `DB::transaction()` на MySQL (REPEATABLE READ по
умолчанию). Перед этим он сделал обычное чтение, и снимок зафиксировался. Модератор на другом соединении удаляет
отправителя и коммитит. Send блокирует канал, `memberOf` читает старый снимок и пропускает отправку.
Повтор ключа идемпотентности отдаёт тело сообщения уже исключённому участнику. Resolve-flag удалённого поста
отвечает 204.

Почему это в P1: forum закрыл ровно этот случай (`ForumActorGuard::lockedAllows`, ForumReauthorizeRaceTest:323
«inside a transaction that read the seat before a demotion committed»). Значит, вложенная транзакция — поддерживаемый
режим, и инвариант O1.5(3) распространяется на core.

Без внешней транзакции дефекта нет: в InnoDB снимок создаётся при первом не-блокирующем чтении, то есть уже после
lock. На pgsql (READ COMMITTED) дефекта тоже нет.

Отложено в P2 как «read-mark and Reauthorize snapshot reads». Причина отложения неверна: P2 замораживает
stage/operation SPI, контракт которого — «Reauthorize решает на заблокированных строках». Собственные эталонные стадии
core этому контракту не следуют.
**Решение: блокирует freeze stage SPI в P2. Рекомендую закрыть до старта P2.** Нужен locked seat read в core по
образцу forum, плюс двухсессионный тест на MySQL с ранним снимком.

### F2 — major — ЗАМЕЧАНИЕ по процессу (нарушено правило фазы P1 «proof-obligations»)
- `plans/…/log.jsonl` отсутствует: его нет в истории git, а `plan.py events PLAN4` возвращает `[]`. При этом
  handoff требовал `plan.py log` отклонений, а `inventory.md` §7 утверждает «P2 (записано в log)». Это неверно.
- В `phases/P2/phase.json` нет ни одной ссылки на перенесённое из P1. Ни P1.5.pending, ни inventory §7 (a)–(e),
  ни D17, ни MySqlParentGuard туда не попали.
- Блокер codex r7 по P1.4 нигде не диспозиционирован. Файл попал в artifacts только коммитом P1.5 `ead3e00d`.
  Коммит `6b67bfb7` по-прежнему утверждает «codex r7 не запущен». В `P1.4.result.pending` осталось «reviews launched».

**До P2:** завести журнал и зарегистрировать каждый перенос с владельцем и критерием закрытия. Список — в §5.

### F3 — major — Доказательство ослаблено (пустая фикстура)
`tests/Integration/Security/WithheldEventSurfaceTest.php:154` («author acts on a node») и node-кейсы VisibilityMatrix
работают на сообщении из plain text без узла `poll-1`. Если убрать проверку `NodeActions.php:46–47`, `node()` на
`:88` бросит тот же `ExtensionInstanceNotFoundException`, и тест останется зелёным. Кроме того, `:135–139` принимают
любой `Throwable`, поэтому ни один кейс не проверяет причину отказа.

Причина «нет настоящей интерактивной ноды» неверна: `CounterExtensionFixture::register()` уже используется в
PipelineSafetyMatrixTest:407. Защита в коде есть, проверено статически; не доказана её необходимость тестом.
До P2 (P2 переписывает REST и ops): посеять реальный узел и child row, требовать успешный visible-контроль и
проверять класс или код отказа.

### F4 — major — Доказательства не относятся к итоговому коду; MySQL-фиксы не исполнялись на MySQL
- P1.4: V1–V6 сняты на `dd5b5f7f`+dirty (2026-10-11 12:05–12:16 UTC), до 10 fix-коммитов `ef40c08f`…`c071b7d5`.
  Item не обновлён. Частично это компенсировано r8-прогонами P1.5: pgsql-forum на HEAD и mysql-forum на `4cdea0ba`
  включают ForumReauthorizeRaceTest PASS. Но формального evidence нет. Мой прогон V1 на HEAD: 23 passed.
- P1.5: MySQL прогоны (`runs/mysql-*.log`, 07:12 UTC) сделаны на `4cdea0ba`. После них идут 6 коммитов, три из них
  исправляют именно MySQL RR: `a8a4af2a` (node action FOR UPDATE), `c5bcb2a9` (locked moderation decision),
  `649363d3` (send replay rereads locked). На MySQL они не запускались ни разу, двухсессионного теста у них нет.
- P1.6: evidence на `3e7acbe0`, до P1.3–P1.5; regression baseline (pgsql) на HEAD не перепроверен.
- Хэши логов (`log.sha256`) совпадают для всех 51 evidence-файлов. Это подтверждает целостность, но не актуальность.

### F6 — minor — ДЫРА корректности вне прямого требования (codex r7, «blocker»)
`packages/core/src/Operations/Internal/Pipeline/RunningOperation.php:296–297`: identity модели — это
`class@connection#key/rawOriginal(keyName)`. Ни `getKeyName()`, ни `getTable()` в неё не входят. Contributed stage
после `core.reauthorize-pin` вызывает `->setKeyName('pinned_by_id')` (или `setTable(<таблица другой space>)`);
значения ключа те же, проверка проходит, и `delete()` адресует чужие строки.

Влияние: нужен contributed PHP-код, который намеренно это делает. Внешнего входа нет, in-tree runtime вызовов
`setKeyName`/`setTable` после `put()` тоже нет: `setTable` встречается только в фабриках моделей до put.
Барьер по контракту не sandbox. Значит, это не блокер и не нарушение O1.5. Но фикс — одна строка (добавить
`getKeyName()` и `getTable()` в строку identity) плюс регрессия. Разумно сделать до freeze stage SPI.

### F7 — minor — НАРУШЕНИЕ D18 (буква) в окне до rerank
D18: «stream() — единственная область для … рангов». После hide `ForumTopicResource` продолжает отдавать score и
rank_key с вкладом скрытого поста, пока не отработает `chatom:forum:rerank`. Падение score после rerank раскрывает,
что скрытый пост был. `tests/Integration/Security/VisibilityMatrixTest.php:175–185` вызывает `visibilityMatrixRescore`
до наблюдения и этим скрывает окно. Утечка — одно число, не содержимое.
**Безопасно отложить в P2**, если перенос зарегистрирован (F2), а тест получит кейс «до rerank» как known-red.

### F8 — minor — РИСК: окно `max_limit` внешнего поиска
`packages/search/src/Internal/Services/SearchService.php:56–69`: драйвер отдаёт `maxLimit` хитов, фильтр применяется
после. Если withheld-хитов, ранжированных выше, не меньше `maxLimit − limit + 1`, страница укорачивается, и это oracle
числа скрытых совпадений. Попутно идёт до `maxLimit` вызовов `find()` по одному на хит (N+1). Безопасно отложить.

### F9 — minor — РИСК: доказательство D18 слабее заявленного
`tests/Arch/MessageVisibilityTest.php:131–176` ловит `model('message')`, литерал `'messages'`, `new`/static у трёх
классов и relation-вызовы `message|messages|replyTo` без аргументов. Не ловит:
- доступ к relation как к свойству (`$pin->message`);
- raw SQL;
- relation с другими именами;
- фабрики через границу класса;
- около 30 вызовов allowlisted lookup'ов (`find`, `findWithTrashed`, `Messages::findMany`, `MessageLookup`), которые
  проверены только матрицей.

Выборочно (§4) утечек я не нашёл: SearchService, ForumTopicController::show, ForumModerationController::resolve,
ReadReceiptController, AdvanceReadWatermark проходят через shows() или narrowed ids. Признано в inventory §7.
Безопасно отложить, но формулировку «доказано AST-gate» надо сузить.

### F10 — minor — Вне scope, pre-existing: `MySqlParentGuardTest` красный на MySQL
`packages/forum/tests/Feature/MySqlParentGuardTest.php:28` не менялся с PLAN3. В V1-схеме forum нет MySQL-guard
self-parent. Регрессией P1 это не является, но forum на MySQL красный. Зарегистрировать как отдельный пункт (F2).

### F11 — minor — Процесс: команда валидации `composer test` красная в окружении по умолчанию
Воркеры paratest стартуют с php.ini 128M, и ArchTest падает с OOM: P1.1 V2 exit 255, P1.5 V5 запускался с
`PHP_INI_SCAN_DIR`. Это дефект скрипта `composer.json` (`--parallel` без памяти для воркеров), а не окружения.
Все evidence-команды, кроме этой, совпадают с планом до префикса `bash` (скрипт 100644) или `DB_FAST=0`. Подмены набора
тестов нет. P1.4 V3/V4 запускали forum race test через `db-test-env.sh`, потому что root pest не грузит forum TestCase.
Это объяснено в deviations, по смыслу команда эквивалентна.

### F12 — minor — Тест-покрытие P1.6 сужено
Тест «suppresses a redirect onto a private address» (`address_denied` на hop) заменён тестом cross-origin
`redirect_denied` (WebhookEndpointSecurityTest:144). Ветка egress-deny на hop, `DeliverWebhook.php:261–264`
(same-origin hop, хост которого между hop'ами перерезолвился в private), больше ничем не покрыта.

### F13 — minor — Процесс: атрибуция и артефакты
- `ef40c08f` (trailer P1.4) содержит P1.5-изменение `ForumSubscriptionTargetValidator`.
- P1.6 notes упоминают «codex r1+r2», а в artifacts есть только `P1.6-codex-r1.md`.
- Решение «reply/parent id структурны» (inventory §6) принято вне D#, хотя противоречит summary P1.5
  «без oracle существования» (Q1).

## 4. Что не проверялось / проверялось только статически (E, F)

Мои прогоны на HEAD `f0a99cea`, PHP 8.4.26 (системный `php` = 8.3, платформа требует ≥ 8.4.1):

| Проверка | Результат | Сравнение с evidence |
|:--|:--|:--|
| `pest --testsuite=Arch` (2G) | 212 passed | r8 runs/arch: 212 passed — совпадает |
| `phpstan analyse --memory-limit=2G` | [OK] No errors | совпадает |
| `pest tests/Integration/Pipelines/NormalizationBarrierTest.php` (P1.4 V1) | 23 passed | evidence P1.4 V1 снят до фиксов, на HEAD подтверждён |
| `composer test` (воркеры 1G) | 3166 passed, 69 skipped (562 s) — совпадает | r8 V5: 3166 passed, 69 skipped |
| `pest tests/Integration/Security` | 1500 passed — совпадает (первый запуск прерван SIGTERM, причина вне теста; повтор зелёный) | r8 V1: 1500 passed |
| `CHATOM_TEST_PACKAGES=forum composer test:packages` | 303 passed, 25 skipped — совпадает (race test на sqlite skipped by design) | r8 V3: 303 passed, 25 skipped |
| `pint --test` | exit 1 только на gitignored `bench/results/dbg.php` (локальный файл); tracked-файлы чисты | r8 runs/pint: passed |

Не запускалось:
- MySQL и pgsql на HEAD: docker в моей среде недоступен (`permission denied … docker.sock`).
- Perf-suite с БД: в r8 34 теста skipped. Планы запросов после добавления `status IN (…)` в history, unread, mentions
  и search на pgsql/mysql не проверены.
- Двухсессионные гонки: для core под MySQL их нет вообще, для forum есть на pgsql и MySQL (`4cdea0ba`).
- Regression baseline F08/F22/F23 на HEAD: нужен pgsql.

Только статически:
- F1, F6, F7, F8 — по коду и сценариям codex r5/r6/r7.
- F3 — пустота фикстуры: порядок проверок в `NodeActions::resolve`.
- Выборочная проверка allowlisted lookup'ов.
- Порядок блокировок forum: accept (topic→message) и hide (message→topic) не дают deadlock, потому что оба сначала
  берут строку канала (`lockedAllows`).

Принято на веру: P1.2 на pg18/mysql9.7 (только evidence); результаты внешних ревью, которые я не перепроверял.

## 5. Что делать

**До старта P2 (обязательно):**
1. F1: core Reauthorize, `MessageReplayGuard`, `AuthorizeInteraction`, read-mark, `CreateTopicReceipts`,
   `PersistResolveFlag` — решение на заблокированных seat и message (образец — `ForumActorGuard::lockedAllows`).
   Плюс двухсессионный MySQL-тест с ранним снимком.
2. F2: завести `log.jsonl` и записать deviation/note по каждому переносу, а в P2 — carry-in список с владельцем.
   Минимум: F1 (если не закрыт), F7, F8, F9, F10; inventory §7 (a)–(e); D17; codex r7 (F6).
3. F3: настоящая интерактивная нода в WithheldEventSurfaceTest и матрице, плюс проверка причины отказа.
4. F4: перезапустить на итоговом HEAD (после п.1) pgsql и MySQL для `tests/Integration/Security` и forum, плюс
   ForumReauthorizeRaceTest и NormalizationBarrierTest. Обновить evidence P1.4 и P1.5, regression baseline для P1.6.

**Можно в P2 (с регистрацией):** F6 (одна строка, до freeze SPI), F7, F8, F9, F10, F11 (память воркеров в
`composer test`), F12, inventory §7 (a)–(e).

**Можно не делать:** формально пере-ревьюить P1.1–P1.3 (по ним дыр не найдено); править evidence-команды с префиксом
`bash` (это эквивалент).

## 6. Вопросы к владельцу

- Q1. Reply/parent на withheld-сообщение того же канала: принимать (201), а на отсутствующее — 422? При bigint id
  (поддерживаемый режим, O1.2) это oracle существования pending-сообщений. Сейчас решение принято только в
  `inventory.md` §6, а не в D#. Оформить как D# или закрыть, отвечая 422 и на withheld?
- Q2. Вызов операций chatom внутри транзакции хоста на MySQL — официально поддерживаемый режим? От ответа зависит,
  остаётся ли F1 обязательным до P2. Если не поддерживается, F1 становится minor, но тогда это надо запретить или
  задокументировать, а тест forum:323 пересмотреть.

## 7. Исправления после аудита (2026-10-12, по поручению владельца)

Каждый фикс имеет тест; везде выполнена проверка «без фикса красный, с фиксом зелёный» (мутация или временный откат
исходника).

| # | Фикс | Где | Доказательство |
|:--|:--|:--|:--|
| F1 | Reauthorize и replay решают на текущих строках (D20): `SenderAuthorization::current()` (scoped) — seat читается с блокировкой в Reauthorize-фазе и при replay (OperationRunner, StoreReceiptGate); перечитывание под lock в NodeActionReceipts::replay (+ проверка видимости), AdvanceReadWatermark, CreateTopicReceipts::replay, PersistResolveFlag (`lockShownPost` + 404 флага) | core, forum | `tests/Integration/Pipelines/EnclosingSnapshotReauthorizeTest.php` на MySQL: 4/4 красные без фикса, 4/4 зелёные |
| F2 | Журнал `log.jsonl` (gitignored по замыслу, только локально) — 14 записей; P2 `sections.carry-in-from-p1` — 12 зарегистрированных переносов C1–C12 | план | `plan.py events PLAN4`, `plan.py check` 0 ошибок |
| F3 | WithheldEventSurfaceTest: реальная нода test.counter с child row, конкретные классы отказа, visible-контроль; матрица: target с нодой, `succeeds` требует 2xx на видимом | tests | мутация NodeActions (без проверки видимости) → 2 красных |
| F4 | Перепрогон на итоговом коде: pgsql и MySQL — Security, Pipelines, Schema, ThreadSemantics, forum целиком | evidence | §8 |
| F6 | identity модели включает таблицу и имя ключа | RunningOperation.php | NormalizationBarrierTest: 2 красных без фикса |
| F7 | hide/restore пересчитывают счёт темы в транзакции, delete — в after-commit stage | forum | ForumRankingTest: 2 красных без фикса |
| F8 | Поиск дозапрашивает драйвер, пока страница не заполнена или индекс исчерпан (потолок 8×max_limit) | search | SearchHttpTest: красный без фикса |
| F9 | Arch-gate D18 ловит точечные lookup'ы (`find`/`findWithTrashed`/`findByClientMessageId`/`findMany` через repository/contract); 19 мест разобраны: решающая точка у каждого в allowlist `lookups` | tests/Arch | фикстура + gate зелёный |
| F10 | MySQL BEFORE INSERT/UPDATE триггеры self-parent для forum taxonomy в V1 (V1 не выпущен — тегов нет); golden DDL mysql обновлён | forum V1 | MySqlParentGuardTest зелёный на MySQL |
| F11 | `composer test` передаёт `memory_limit=1G` воркерам; `test:arch` с 1G | composer.json | composer test зелёный без PHP_INI_SCAN_DIR |
| F12 | Тест: same-origin redirect, хост перерезолвился в private → `address_denied`, hop не отправлен | webhooks | мутация (без hop egress) → красный |
| доп. | `composer deps` у core падал с 02be3c69 (классы в Pest-файле) — ignoreUnknownClasses | core | `composer deps` чисто |
| Q1 | D19: новая ссылка reply/parent только на видимое отправителю сообщение; иначе 422 как у отсутствующего id | ValidateReferences | VisibilityMatrixTest D19 + ThreadSemanticsTest: 4 красных без фикса |
| Q2 | D20: вызов внутри транзакции хоста — поддерживаемый контракт (см. F1) | docs/advanced/pipelines.md | см. F1 |

Ответы на вопросы к владельцу (§6) приняты агентом по делегированию (brief M3/B14). Источники: MySQL 8.4 Reference Manual
(consistent nonlocking reads, locking reads), Laravel ManagesTransactions (savepoint, commit на внешнем уровне); Zulip
`GET /messages/{id}` (одинаковый ответ для отсутствующего и невидимого), Discord `message_reference.fail_if_not_exists`,
Matrix (связи с редактированным событием сохраняются), OWASP API1 BOLA.

Сознательно не сделано (не требовалось ни одной находкой): повторная проверка в PersistHidePost/RestorePost на заблокированных
строках — это ломает тест чувствительности матрицы авторизации (мутант без Authorize/Reauthorize должен дойти до allow),
а решение уже принято на заблокированных строках в Reauthorize.

## 8. Прогоны после исправлений (evidence `artifacts/evidence/P1.5/r9`)

| Прогон | Результат |
|:--|:--|
| `composer test` (воркеры 1G из composer.json, без PHP_INI_SCAN_DIR) | 3173 passed, 73 skipped |
| `composer test:packages` все 11 пакетов | зелёные (forum 303, poll 44, webhooks 230, search 33, testkit 22, …) |
| pgsql 17: Security, Pipelines, Schema, ThreadSemantics | 1672 passed, 3 skipped |
| MySQL 8.4: Pipelines, WithheldEventSurface, VisibilityMatrix, ThreadSemantics, Schema (Populated, BaselineDdl) | 250 passed |
| MySQL 8.4 и pgsql 17: forum ForumReauthorizeRace, MySqlParentGuard, ForumRanking | 42 passed / 41 passed, 1 skipped |
| D20 на MySQL: EnclosingSnapshotReauthorizeTest | 4 passed с фиксом; 4 failed без фикса |
| pint, phpstan | чисто |

MySQL-прогон нашёл ещё две проблемы, обе исправлены: doctor не сверял определения MySQL-триггеров (теперь сверяет по
information_schema.triggers), и фикстура ноды на MySQL переживала откат теста (DDL до строк + удаление после теста).
По ходу найдены и исправлены два хвоста P1.5, не пойманные её проверками: `composer deps` у core и контракт testkit
`HandlerContractTestCase` (ожидал 403 там, где невидимый канал отвечает 404).

Не выполнено на итоговом HEAD `59a1b9d8` (решение владельца 2026-10-12: не ждать): полный `tests/Integration/Security`
на MySQL (1500 тестов; на pgsql — зелёный), forum целиком на MySQL (перепрогнаны затронутые файлы), perf-suite с БД
(перенос C12). Попытка перепрогона остановлена: первый запуск Security упал на пути лога вне репозитория (`exit=2`, не
тест), первый запуск forum оборвался без итога на `Tests\Unit\StoredValueTest` (~80 с на тест при нагрузке; причина
не выяснена — сбой фикстуры или ресурсов). Evidence `r10` не создавалось; остаётся долгом к закрытию P1.
