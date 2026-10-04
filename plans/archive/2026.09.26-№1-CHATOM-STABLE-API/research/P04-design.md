# P04 — implementation dossier (дизайн 2026-09-27)

Нормативное приложение к `phases/P04/P04.md` и `P04.1`–`P04.6` по стандарту детализации (`plan.md` §Rules). Исполнитель читает:
свой item → §1 → §2 → нужные подразделы §3 → свою секцию §4 → §5 → `artifacts/P04-design/examples.md` и `artifacts/P04-design/code/`.
Факты получены на коммите `18fdea8` (до P02) и **спроецированы на имена после P03** скриптом `artifacts/P04-design/scripts/p04-facts.php`
(карта P02 → карта модулей P03 → правила терминов P03). Числа §3 — эталон формы; на реальном пост-P03 дереве исполнитель перегенерирует
(§3.0) и сверяет классы расхождений по playbook, кроме помеченных `=`.

`D=plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P04-design`, `A=plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P04` (каталог исполнения,
создаётся в P04.1). Команды — от корня репозитория.

## 0 Self-check (тест самодостаточности)

| Вопрос | Ответ |
|:--|:--|
| Какие факты исполнитель ищет сам? | Нет. Инвентарь не-internal типов с зоной/модулем — `$D/facts/inventory-final.tsv` (549 типов, 276 не-internal); межпакетные ссылки — `xpkg-final.tsv`; публичные члены (включая сервисы за фасадом) — `members-final.tsv`; предложенный вердикт/item каждого не-internal типа — `$D/classification-p04.tsv` (276 строк, правила §3.2); вызовы фасада — `facade-callers.tsv` (форма; перегенерация §3.0); коды ошибок и категории — §3.6; ключи HTTP Resource — §3.5; готовый код гейта/манифеста/атрибутов/ядра DTO — `$D/code/**` (проверен); эталон вывода гейта на фикстурах — `expected-violations.txt`. Всё, что зависит от исполнения P02/P03, регенерируется командой §3.0 с реакцией в playbook. |
| Какие решения остаются исполнителю? | implementation-items (P04.1, P04.3, P04.5, P04.6) — нет (развилки §5, D-P04-01…24). frontier-items (P04.2, P04.4) — только перечисленные в их секциях §4 варианты с критериями выбора; каждое отклонение от нормативной таблицы `examples.md §P04.2-api` / `classification-p04.tsv` — строкой `D-P04-X*` в Completion Notes с критерием. |
| Чем доказывается готовность? | Validation items: `vendor/bin/pest tests/Arch/ApiClassificationTest.php` (baseline сужается; в P04.5 — файла нет), `php scripts/generate-api-manifest.php --check`, `tests/Arch/ErrorCodesTest.php`, `composer check`, `composer test:packages`, `composer test:golden` (wire не меняется, кроме 2 кодов attachments в P04.3), docs claim gate, `bash scripts/test-quality-sensitivity.sh` (`GATE-API`), JS для P04.3. |

## 1 Окружение исполнения

- Как P03 (`research/P03-design.md §1`): `$PHP84` (контейнер PHP 8.4, P01), `$NODE24` (Node 24 + pnpm 12); свой `vendor/` на worktree;
  тесты последовательно. Хост PHP 8.3 годится для read-only скриптов плана (`p04-facts.php`, `classify-p04.php`).
- P04.1 добавляет в корневой `require-dev`: `nikic/php-parser:^5.4`, `phpstan/phpdoc-parser:^2.3` (E2; сейчас транзитивны) →
  `$PHP84 composer update nikic/php-parser phpstan/phpdoc-parser --no-interaction`.
- После перемещений классов (internalize) — как P03: `$PHP84 composer update 'axiomasoft/*' --no-interaction && $PHP84 composer dump-autoload`.
- Перемещения типов (internalize/replace-перенос) — инструментом P03 `artifacts/P03-design/scripts/relayout.php` с картой-CSV формата
  `item,action,old_fqcn,new_fqcn,new_package,note` (`$A/relayout-P04.<n>.csv`, строки — из `classification-p04.tsv`, `action=move`); ручные правки — только остаток.
- Рабочий каталог инструментов — `var/p04/` (игнорируется).
- Порядок items (D-P04-01): **P04.1 → P04.3 → P04.2 → P04.6 → P04.4 → P04.5**, серия коммитов на item; после каждого — Validation item целиком.

## 2 Карта кода (что меняется и кем; имена после P03)

| Файл/каталог | Что сейчас (после P03) | Item |
|:--|:--|:--|
| `packages/core/src/Attributes/` | нет | P04.1 (+ `CORE_MODULES` += `Attributes`) |
| `tests/Arch/Support/{ApiSurface,ApiManifest,ApiManifestPlatform}.php`, `tests/Arch/{ApiClassificationTest,ApiManifestTest}.php`, `tests/Arch/api-classification-baseline.json`, `tests/Arch/fixtures/api/**` | нет | P04.1 |
| `tests/Arch/Support/PublicApiSnapshot.php`, `tests/Arch/PublicApiSnapshotTest.php`, `tests/Arch/__snapshots__/api-surface.snapshot.php`, `scripts/update-api-snapshot.sh` | golden поверхности (P03: `moduleRoots()`) | P04.1 удаляет (заменён манифестом) |
| `packages/*/resources/contracts/php-api.json` | нет | P04.1 создаёт; P04.2–P04.6 перегенерируют |
| `scripts/docs-claim-gate.php:166`, `tests/Consumers/Docs/DocsClaimGateTest.php:27`, `tests/Consumers/Docs/claim-manifest.json` (4 claims `api-surface`) | читают старый snapshot | P04.1 (`chatomDocsSurface`), P04.2 (методы фасада/Actor) |
| `scripts/test-quality-sensitivity.sh` `GATE-SNAPSHOT` | мутация golden | P04.1 → `GATE-API` |
| `composer.json` scripts `test:api-snapshot*`, `.github/workflows/ci.yml:55` | старый snapshot | P04.1 |
| `tests/Consumers/Laravel/ExampleSurfaceTest.php` | запрет `\Internal\` (P03) | P04.1 (+ классификация) |
| `packages/core/src/Errors/**` (`ChatomException`, `ErrorCode`, `Internal\Services\ErrorRegistry`), `packages/core/src/Http/Internal/Contract/{ErrorStatus,HttpError}.php`, `ChatomServiceProvider::renderChatomException` | код из реестра по `instanceof`; статус по коду | P04.3 |
| `packages/*/src/**/Exceptions/*.php` (41 тип, §3.8), `*\Enums\*TransitionCode` (6) | подклассы без кода; transition-исключения с `outcome` | P04.3 |
| `packages/core/js/src/types.ts` (`ChatomErrorCode`), `docs/reference/{rest-wire,rest-api}.md`, `docs/features/attachments-and-search.md` | коды attachments в ядре | P04.3 |
| `packages/core/src/{Chatom.php,Facades/Chatom.php}` | accessors → сервисы (`channels(): ChannelService` …) | P04.2 |
| `packages/core/src/<Module>/Internal/Services/*Service.php` (Channel, Message, Reaction, Pin, Mention, ReadReceipt, Typing, Presence, ExtensionAction) | методы на моделях/`Actor` (§3.4) | P04.2 (адаптеры `…Api` поверх; сами сервисы не переписываются) |
| `packages/core/src/Actors/**` (`Contracts\{Actor,ActorProvider}`, `ActorIdentity`) | `ActorProvider` = бывш. `UserResolver` (`resolveFromRequest`, `resolveById`) | P04.2 |
| `packages/core/src/Documents/ChatomDocument.php` | документ сообщения | P04.2 → `Documents\Data\MessageDocument` |
| `packages/{presence,forum,attachments,search}/src/**` (вызовы фасада/корня, §3.7) | `Chatom::typing()` и т.п. | P04.2 |
| `docs/**` (≈120 вызовов фасада, §3.7), `scripts/laravel-comments-scenario-runner.php` (8), `tests/Feature/*` (3), `examples/**` | старый фасад | P04.2 |
| `packages/core/src/<Module>/Events/*.php` (19) + потребители (broadcasting `BroadcastDomainEvents`, forum listeners/search) | события несут модели | P04.6 |
| `packages/core/src/**/Http/Resources/{Channel,Message,Member,Pin,Mention,Reaction}Resource.php` + контроллеры | Resource(модель) | P04.6 (Resource(view)) |
| exposed/seam/root типы (§3.2, `classification-p04.tsv` item P04.4) + companions-импорты | вне `Internal` до вердикта | P04.4 |
| `docs/reference/{public-api.md (новый), semver-policy.md, api-snapshot.md, php-exports.md, public-surface.md, extension-points.md}`, `scripts/generate-api-reference.php` | ручные списки | P04.5 |

## 3 Предвычисленные факты

### 3.0 Воспроизведение

При дизайне (read-only, хост PHP 8.3):
```bash
composer require --working-dir=$SCRATCH/pp nikic/php-parser:^5.4 phpstan/phpdoc-parser:^2.3
PHP_PARSER_AUTOLOAD=$SCRATCH/pp/vendor/autoload.php php $D/scripts/p04-facts.php   # types=549 zones={"exposed":64,"internal":273,"public":181,"root":14,"seam":16,"testing":1} xpkg=170 members=926
php $D/scripts/classify-p04.php                                                        # rows=276 unmatched=0
```
При исполнении (P04.1 шаг 1, на реальном пост-P03 дереве): инвентарь строится **не** проекцией, а самим гейтом —
`$PHP84 vendor/bin/pest tests/Arch/ApiClassificationTest.php` с `CHATOM_UPDATE_API_BASELINE=1` → baseline; сверка R2-множества с
`classification-p04.tsv` командой `php $D/scripts/crosscheck-p04.php` (§4 P04.1 шаг 6). Вызовы фасада — `git grep -nE` из §3.7.

### 3.1 Инвентарь (`facts/inventory-final.tsv`)

549 типов после P03 (557 − 8 мостов): internal 273 · public 181 · exposed 64 · root 14 · seam 16 · testing 1. Не-internal = **276**
(core 208, forum 22, attachments 16, webhooks 11, poll 4, voice-message 4, broadcasting/presence/search по 1 — провайдеры, …).
Зоны: `public` — верх модуля (`Contracts/Data/Enums/Events/Exceptions`); `exposed` — вне `Internal` по exposure-правилу P03; `root` — провайдеры,
`*Config`, фасад, `Chatom`, `ChatManager`; `seam` — `Plugins\Legacy\*`, `LegacyRegistration`, `<Pkg>\Legacy\*` (P02).

### 3.2 Предложение классификации (`classification-p04.tsv`, `scripts/classify-p04.php`)

| Item | api | spi-implement | spi-call | internalize | replace | Всего |
|:--|--:|--:|--:|--:|--:|--:|
| P04.2 | 8 | 2 | — | 11 | 7 | 28 |
| P04.3 | 42 | — | — | 6 | — | 48 |
| P04.4 | 14 | 40 | 42 | 80 | 5 | 181 |
| P04.6 | 19 | — | — | — | — | 19 |
| **=** | 83 | 42 | 42 | 97 | 12 | **276** |

Правила (первое совпадение): E1–E3 (ошибки), A1–A13 (Application API), V1 (события), S1–S8 (SPI implement), C1–C8 (SPI call),
I1–I6 (internalize), R1–R4 (корни/тестовые/payload). `confidence=firm` — нормативно; `review` — предложение frontier-item P04.4
(критерии §4 P04.4). Новые типы P04 (атрибуты, ids, views, команды, интерфейсы модулей, `ErrorCategory`, companion `*ErrorCode`,
SPI-замены) в таблицу не входят — они создаются уже помеченными.

Межпакетные ссылки после P03 (`xpkg-final.tsv`, 170 пар importer→тип; без `importer=core`): на exposed 67, public 82, root 8.
Больше всего: forum→`SpaceTransaction` 17 файлов, forum→`Message` (модель) 14, forum→`Space`/`SpaceRegistry` 13/13, forum→`Actor` 15,
forum→`Channel` 11, forum→`HasChatomKey` 8, forum/`Controller` 7. Это нагрузка P04.4 (R6 → 0).

### 3.3 Корень и фасад сейчас (после P03)

`Chatom\Chatom` (final readonly): `channels(): ChannelService`, `messages(): MessageService`, `reactions(): ReactionService`, `pins(): PinService`,
`readReceipts(): ReadReceiptService`, `typing(): TypingService`, `presence(): PresenceService`, `space(string $name = 'default'): Space`,
`spaces(): SpaceRegistry`, `registerSpace(ChatSpaceProvider|Space $space): void`. `Facades\Chatom` — те же `@method static`.
`ChatManager` (драйверы): `broadcastDriver/storageDriver/pushDriver/searchDriver/presenceStore(?string $name)`, `extend(string $type, string $name, Closure)`.

### 3.4 Сервисы за фасадом (`members-final.tsv`, фильтр `Internal\Services\*Service`)

`ChannelService`: `create(CreateChannelData): Channel`, `direct(Actor, Actor, ?string $space)`, `find(string $id, ?string $space): ?Channel`,
`query(Actor, QueryChannelsData): CursorPaginator`, `update(Channel, array $attributes, Actor, int $expectedRevision)`, `addMember(Channel, Actor, MemberRole, ?Actor $caller)`,
`removeMember`, `updateRole(…, ?int $expectedRevision, ?Actor $caller)`, `mute(…, ?DateTimeInterface $until, …)`, `unmute`, `archive/unarchive/delete(Channel, Actor, int $expectedRevision)`.
`MessageService`: `send(SendMessageData): Message`, `edit(Message, EditMessageData, Actor)`, `delete(Message, Actor, DeleteScope, int)`, `purge(Message)`, `history(Channel, ?string $cursor, ?int $limit)`.
`ReactionService`: `add/remove(Message, Actor, string $emoji)`, `summary(Message, ?Actor $for): Collection`. `PinService`: `pin/unpin(Message, Actor)`, `pinsFor(Channel, cursor, limit)`.
`MentionService::forActor(Actor, cursor, limit, ?string $space)`. `ReadReceiptService` (exposed): `markRead(Channel, Actor, ?Message $upTo, ?string $requestedMessageId)`, `unreadCount`, `totalUnread(Actor, ?string $space)`, `readBy(Message): Collection`.
`TypingService`: `start/stop(Channel, Actor)`, `typingIn(Channel)`. `PresenceService`: `heartbeat/markOffline/isOnline/lastSeen(Actor)`, `onlineInChannel(Channel)`.
`ExtensionActionService::act(Message, string $instanceId, string $actionId, mixed $value, Actor, ?string $idempotencyKey, ?string $space): array`.
Внутренний send-результат с receipt — `SendMessageResult{message, code: ReceiptCode, data}` (Operations\Data; A5 → Internal).

### 3.5 Ключи HTTP Resource (источник полей views)

| Resource | Ключи wire |
|:--|:--|
| Channel | `id type name title frozen revision member_count settings extra_data last_message_at archived_at locked_at created_at updated_at` |
| Message | `id channel_id sender_id type status content attachments extensions body silent reply_to_id parent_id reply_count reaction_summary client_message_id position revision extra_data edited_at created_at updated_at viewer_state extra` (после P02.4 `attachments` = contributed field) |
| Member | `channel_id user_id role unread_count notifications joined_at left_at muted_until last_read_at last_read_message_id` (после P03.4 `user_id` может быть переименован glossary-строкой — сверить) |
| Pin | `id channel_id message_id message pinned_by pinned_at` |
| Mention | `id message_id message created_at` |

### 3.6 Коды ошибок ядра и категории (`ErrorCode` после P03; категория = прежний статус `ErrorStatus`)

| Категория (HTTP) | Коды |
|:--|:--|
| NotFound (404) | `channel_not_found`, `message_not_found`, `extension_instance_not_found`, `unknown_space`; + `actor_not_found` (P04.3) |
| Forbidden (403) | `not_a_member`, `action_not_allowed`, `reaction_not_allowed`, `unauthorized` |
| Unauthenticated (401) | `unauthenticated` |
| PreconditionFailed (412) | `stale_revision` |
| Conflict (409) | `fingerprint_mismatch`, `fingerprint_version`, `duplicate_extension`, `receipt_contention`, `receipt_isolation`, `receipt_intent`, `frozen` |
| RateLimited (429) | `rate_limit_exceeded` |
| Unavailable (503) | `storage_driver_unavailable` |
| NotImplemented (501) | `feature_unavailable` |
| Internal (500) | `invalid_extension_definition`, `internal_error` |
| Invalid (422) | `capability_absent`, `direct_channels_unsupported`, `frozen_definition`, `invalid_channel_type`, `invalid_configuration`, `invalid_intent`, `invalid_pipeline`, `message_rejected`, `mixed_connection`, `repair_refused`, `shared_storage`, `stale_scope`, `unknown_extension`, `unknown_space_connection`, `validation_failed`; + `invalid_command`, `unknown_actor_type`, `unknown_event` (P04.3) |
| удаляются из ядра | `attachment_too_large` → `attachments.too_large` (TooLarge/413), `attachments_disabled` → `attachments.disabled` (Invalid/422) |

(Имена после P03: `unknown_panel*` → `unknown_space*` правилом S02. Если glossary v1 переименовал ещё что-то — брать значения из кода.)

### 3.7 Вызовы фасада/корня (`facts/facade-callers.tsv`, 167 строк на pre-P02 дереве)

docs 96 (concepts 36, features 28, guide 24, reference 8), packages/core 33 (контроллеры — через корень `Chatom`; остаются на сервисах, D-P04-13),
forum 11, presence 8, attachments 3, search 2, `scripts/laravel-comments-scenario-runner.php` 8, tests/Feature 3, tests/Arch 1.
Перегенерация на пост-P03 дереве:
```bash
git grep -nE "Chatom::(channels|messages|reactions|pins|readReceipts|typing|presence|space|spaces|registerSpace)\b|->(readReceipts|typing|presence|registerSpace)\(|use Chatom\\\\Chatom;|use Chatom\\\\Facades\\\\Chatom;" -- ':!plans' ':!audits' > var/p04/facade-callers.txt
```

### 3.8 Исключения (41 тип, все `public`)

Прямые наследники `ChatomException` — 34; от `InvalidConfigurationException` (не final) — 4 (`FrozenDefinition`, `Spaces\SharedStorage`, `StaleScope`,
`UnknownSpaceConnection`); вне иерархии — `Events\Exceptions\UnknownEventException` (`InvalidArgumentException`), `VoiceMessage\…\MediaProbeUnavailableException`
(`RuntimeException`); корень `Errors\Exceptions\ChatomException` (abstract). Transition-исключения (5) несут `outcome` enum.

### 3.9 Находки дизайна

- F-P04-01: `ForumPanelMisconfiguredException` (после P03 — `ForumSpaceMisconfiguredException`) наследует `ChatomException`, но отсутствует в
  `ErrorRegistry` → при рендере бросит `InvalidArgumentException('Unregistered chatom exception …')`. Устраняет P04.3 (код `forum.space_misconfigured`).
- F-P04-02: `OutboxRelay::__construct` ссылается на `EventIntentFanout` (pre-P02) — тип расщеплён P02.3 (`move-map-p02.csv:22`); сигнатура на
  пост-P02 дереве иная, в проекции оставлена как есть (не влияет на вердикт C7).
- F-P04-03: `getTemplateTagValues()` phpdoc-parser не возвращает `@template-covariant` (прототип) → гейт собирает все `@template*`-теги сам.

## 4 Runbooks, playbooks (implementation) и варианты/критерии (frontier)

Общее: «стоп» = остановить item, записать факт + команду воспроизведения в Completion Notes, эскалировать владельцу. Перед item — `git status` чистый.

### P04.1 — атрибуты, гейт, манифест (implementation/high)

0. `mkdir -p $A && git rev-parse HEAD > $A/base-ref.txt`.
1. `$PHP84 composer require --dev nikic/php-parser:^5.4 phpstan/phpdoc-parser:^2.3 --no-interaction` → exit 0.
2. Скопировать файлы по `examples.md §P04.1-files` (атрибуты, `ApiSurface`, `ApiManifest`, фикстуры); написать `ApiManifestPlatform`, два теста,
   генератор по §P04.1-platform/-gate-test/-manifest-test/-generator. `CORE_MODULES` += `'Attributes'`.
3. `$PHP84 vendor/bin/pest tests/Arch/ApiClassificationTest.php --filter='negative fixtures'` → 1 passed (вывод = `expected-violations.txt`, 11 строк).
4. `CHATOM_UPDATE_API_BASELINE=1 $PHP84 vendor/bin/pest tests/Arch/ApiClassificationTest.php --filter='classifies'` → файл baseline создан;
   `jq '.violations|map(split(" ")[0])|group_by(.)|map({(.[0]):length})|add' tests/Arch/api-classification-baseline.json` →
   `{"R2": ≈276, "R6": ≈400}`, **R1/R3/R4/R5 отсутствуют**.
5. Повторный прогон без env → 2 passed.
6. Сверка с проекцией: `php $D/scripts/crosscheck-p04.php` (читает baseline R2 и `classification-p04.tsv`) → `missing_in_baseline=0 extra_in_baseline=N` с
   перечислением; каждое расхождение объяснимо Known Deviations P02/P03 (новый/удалённый тип) → записать в Completion Notes; иначе стоп.
7. `php scripts/generate-api-manifest.php` → exit 0 (два прогона одинаковы), 9 файлов `packages/*/resources/contracts/php-api.json`
   (`full` без `src/` — нет файла); `php scripts/generate-api-manifest.php --check` → exit 0.
8. Retire (§P04.1-retire), claim gate (§P04.1-claim-gate), `ExampleSurfaceTest` (§P04.1-examples), sensitivity `GATE-API`, composer/CI, excludes.
9. `$PHP84 composer check`, `$PHP84 composer test:packages`, `$PHP84 composer test:golden`, `php scripts/docs-claim-gate.php`,
   `bash scripts/test-quality-sensitivity.sh` → зелёные. Независимое ревью (full).

Playbook P04.1:
- R1/R3/R4/R5 в baseline на шаге 4 → в продукте уже есть маркер/атрибут (не должно быть) или гейт ошибается: вывести строку, сверить с правилом
  §P04.1-rules; дефект гейта → **стоп** (код гейта нормативен).
- `ReflectionException: Class … does not exist` при `types()` → файл в `src/` без автозагрузки (опечатка namespace или файл-скрипт) → записать,
  исключить **только** если это не класс (`return`-файл); класс с неверным namespace — дефект P03 → стоп.
- `Error: Cannot declare class …` в тесте фикстур → фикстура попала в автозагрузку продукта (classmap/PSR-4) → проверить excludes, фикстуры
  подгружаются только автозагрузчиком теста.
- Манифест недетерминирован → порядок: `ksort` по типам/членам, сортировка списков платформы; `json_encode` флаги как в `ApiManifest::encode`.
- `ServiceProvider::publishableProviders()`/`Route::getControllerClass()` нет в установленной Laravel (**VERIFY-AT-EXEC**:
  `$PHP84 php -r 'require "vendor/autoload.php"; var_dump(method_exists(Illuminate\Support\ServiceProvider::class, "publishableProviders"), method_exists(Illuminate\Routing\Route::class, "getControllerClass"));'`
  → `true true`) → при `false`: publish-tags — из `ServiceProvider::$publishGroups` через `Closure::bind`, маршруты — `$route->getAction('controller')` до `@`.
- Docs claim gate краснеет на `snapshot-*` → `chatomDocsSurface` не нашёл тип: FQCN в claim — старое (до P03) имя → обновить claim (не гейт).

### P04.3 — исключения и коды (implementation/high)

1. Скопировать `$D/code/packages/core/src/Errors/**` (ErrorCode — полный список §3.6, категории по таблице); `ErrorStatus::http(ErrorCategory)`;
   `renderChatomException`, `HttpError::abort` по `examples.md §P04.3-errors`.
2. 41 исключение (§3.8) → конструктор `ChatomException(code, category, message, context)` через фабрики; каждое `#[Api(since: '1.0')]`;
   `UnknownEventException`, `MediaProbeUnavailableException` → extends `ChatomException`. Контекст — только id/лимиты.
3. Transition: `outcome` → код; `*TransitionCode` (6) → `…\Internal\Enums\` (relayout); forum (`MessageTransitionCode` ×2) → `$e->is(ErrorCode::…)`.
4. Companion enums: `AttachmentsErrorCode`, `VoiceMessageErrorCode`, `ForumErrorCode`; `ValidateAttachments` → `AttachmentsDisabledException`.
5. Удалить `ErrorRegistry`, `Plugins\Legacy\ProvidesErrorCode` (+ реализации); `tests/Arch/ErrorCodesTest.php` (§P04.3-errors).
6. TS union + docs (§P04.3-errors); golden: `php scripts/golden.php` — ожидаемо меняются только тела с `attachment_too_large`/`attachments_disabled`
   → обновить golden **картой** (`tests/Golden/rename-map.json` += 2 записи `"attachment_too_large": "attachments.too_large"`, `"attachments_disabled": "attachments.disabled"`,
   `golden.php apply-map && check-map`, механизм D-P03-21).
7. Baseline: `CHATOM_UPDATE_API_BASELINE=1 … ApiClassificationTest` → сужение (R2 строк исключений/кодов нет); `generate-api-manifest.php`.
8. `composer check`, `test:packages`, `test:golden`, docs claim gate, `$NODE24 pnpm -r typecheck test build` → зелёные.

Playbook P04.3: исключение без фабрики, бросаемое `new X($msg)` в N местах → добавить фабрику, заменить вызовы (`git grep -n "new X("`);
`InvalidArgumentException: Error context key …` в тестах → контекст с секретным/нескалярным ключом → убрать ключ (не ослаблять guard);
статус HTTP изменился в golden для кода ядра → категория в `ErrorCode::category()` не совпала с §3.6 → исправить категорию; `ErrorCodesTest`
падает на префиксе → значение companion-кода не `<slug>.` → исправить значение (+ TS/docs).

### P04.2 — Application API (frontier/high): варианты, критерии, acceptance

Нормативно: `examples.md §P04.2-api` (10 интерфейсов, методы, DTO, views, фасад, акторы), код ядра `$D/code/packages/core/src/{Actors,Channels,Messages,Spaces,Support}/**`.
Строки `classification-p04.tsv` item P04.2 (28) выполняются как указано.

| Развилка | Варианты | Критерий выбора | Рекомендация дизайна |
|:--|:--|:--|:--|
| Имя/форма update-полей «не менять» vs «очистить» | (a) `null` = не менять; (b) sentinel `Unset` enum; (c) отдельные команды `RenameChannel` | простота + отсутствие магии; текущее поведение `update(array)` | (a); очистка title/name — пустой строкой (как сейчас в HTTP) |
| `ReactionView` в `MessageView::$reactions` | (a) список views; (b) `array<string,int>` | согласованность с wire `reaction_summary` | (a) |
| Где резолвится `?SpaceId` | (a) в каждом адаптере через `SpaceDefinitions`; (b) в DTO | DTO без зависимостей | (a) |
| Страница | `Page<T>` с `nextCursor` | совпадение с `CursorPaginator`-семантикой HTTP | единый `Support\Data\Page` |
| Конфиг акторов | `chatom.actors.providers` (список FQCN) + `chatom.actors.user_model` + `chatom.actors.default_type` | минимальная правка до P05 | как в examples; P05 типизирует |

Acceptance: (1) `Chatom::…()` возвращают только интерфейсы таблицы; `@method static` = 10 строк; (2) каждый метод принимает ≤1 DTO,
возвращает view/`Page`/скаляр/`void`; ни один `#[Api]`-тип P04.2 не ссылается на модель/`Internal` (R5 = 0 для них); (3) `ActorRef` — единственная
форма актора в командах/views (grep `Actor \$` в `…\Data\` = 0); (4) companions/docs/tests/scenario-runner переведены (регенерированный список §3.7 = только
контроллеры core на корне → 0 после перевода на внутренние сервисы); (5) worked-тест: `users.id=1` и `bots.id=1` — два разных `ActorRef`, `ActorDirectory::resolveMany`
возвращает оба (провайдер `bot` — тестовый); (6) baseline сузился на строки P04.2; манифест перегенерирован; `composer check`, `test:packages`,
`test:golden` (wire не меняется), docs claim gate зелёные. Независимое ревью (full).

### P04.6 — события и Resources на views (implementation/high)

| Событие | Payload после (все `public`, `final readonly`, `#[Api]`) |
|:--|:--|
| `ChannelCreated`, `ChannelUpdated` | `SpaceId $space, ChannelView $channel` |
| `ChannelArchived` | `SpaceId $space, ChannelView $channel, bool $archived` |
| `MemberAdded` | `SpaceId $space, ChannelId $channel, MemberView $member` |
| `MemberRemoved` | `SpaceId $space, ChannelId $channel, ActorRef $member` |
| `MemberRoleChanged` | `SpaceId $space, ChannelId $channel, MemberView $member, MemberRole $previousRole` |
| `MessageSending` | `SendMessage $command` (до записи; P06 заменит стадией) |
| `MessageSent` | `SpaceId $space, MessageView $message, ?string $clientMessageId` |
| `MessageEdited` | `SpaceId $space, MessageView $message` |
| `MessageDeleted` | `SpaceId $space, MessageView $message, ActorRef $actor, DeleteScope $scope` |
| `MessagePinned` | `SpaceId $space, PinView $pin` |
| `MessageUnpinned` | `SpaceId $space, ChannelId $channel, MessageId $message, ActorRef $actor` |
| `ReactionAdded`, `ReactionRemoved` | `SpaceId $space, ChannelId $channel, MessageId $message, ActorRef $actor, string $emoji` |
| `MessagesRead` | `SpaceId $space, ChannelId $channel, ActorRef $reader, MessageId $lastRead` |
| `PresenceChanged` | `ActorRef $actor, bool $online` |
| `TypingStarted`, `TypingStopped` | `SpaceId $space, ChannelId $channel, ActorRef $actor` |
| `ExtensionUpdated` | `SpaceId $space, ChannelId $channel, MessageId $message, string $instanceId, string $type, int $version, array $data, ActorRef $actor, ?string $idempotencyKey, ?array $viewerState` |

Runbook: 1) Resources `Channel/Message/Member/Pin/Mention/Reaction` принимают view (`MessageResource::make(MessageView $view, ?array $viewerState = null)`);
контроллеры: сервис → модель → `…ViewMapper` (P04.2) → Resource; 2) события по таблице, диспетчеризация в сервисах с views; 3) broadcasting
`BroadcastDomainEvents` и forum listeners/search — на поля views; 4) `composer test:golden` → **без изменений** (wire тот же; любое отличие = дефект
маппинга, не golden); 5) baseline/манифест; `composer check`, `test:packages`; ревью full.
Playbook: golden-дифф поля → сравнить `ViewMapper` с Resource до P04.6 (`git show $(cat $A/base-ref.txt):<resource>`), исправить маппер;
forum-тест поиска падает на id → брать `$event->message->id->value` (string), колонка bigint — приведение как было в модели;
событие нужно listener-у с моделью (нет поля во view) → **стоп** (дизайн view неполон; добавить поле во view — решение с записью `D-P04-X*`).

### P04.4 — SPI-инвентарь и перевод companions (frontier/high): варианты, критерии, acceptance

Вход: `classification-p04.tsv` (181 строка item P04.4: 40 spi-implement, 42 spi-call, 80 internalize, 5 replace, 14 api), `xpkg-final.tsv`,
эскизы `examples.md §P04.4-spi`, D24, D31.

Критерии вердикта (в порядке применения): (1) есть first-party потребитель вне пакета-владельца или документированный сценарий (docs/examples) →
Api/Spi, иначе internalize; (2) тип реализуют/наследуют снаружи → `Spi(IMPLEMENT)`, только вызывают → `Spi(CALL)`, приложение вызывает → `Api`;
(3) сигнатура тянет модель/`Internal` → reshape (views/ids/`ActorRef`) или replace новым узким интерфейсом; (4) тип заменяет фаза-владелец до rc.1
(P05 Config, P06 pipeline, P07 schema, PLAN3.P08 registrar/nodes, PLAN3.P10 wire) → классифицировать как interim SPI сейчас (D-P04-15), без reshape сверх нужного для R5/R6;
(5) не превращать в Spi «на всякий случай».

| Развилка | Варианты | Критерий | Рекомендация |
|:--|:--|:--|:--|
| Модели D24 | A: abstract `#[Spi(IMPLEMENT)]` база + `final Default<X>` в `Internal\Models`, companions через `Space::model()`; B: конкретный не-final класс `#[Spi(IMPLEMENT)]` | D24 («абстрактные base-модели»); корректность override в companions | **A** (B — только D# с обоснованием) |
| `SenderAuthorization`/`SpacePolicyResolver` | A: `Authorizer` Spi CALL (эскиз); B: оставить классы как Spi CALL | сигнатуры без моделей; forum ×5, search/attachments/presence | **A** |
| `SpaceTransaction`/`SpaceRegistry` | A: интерфейсы `SpaceTransactions`/`SpaceDefinitions` (эскиз); B: static-класс как Spi CALL | testability, static mutable запрещён (архитектура §1.6) | **A** |
| Репозитории (`*Repository`) | A: internalize, forum/search → `Messages::find` + новый `FindMessages` (Api) ; B: Spi CALL `MessageReader` | D24, минимальность | **A**; если forum нужен запрос вне Api (по позиции/родителю) → B узкий `MessageReader` с views |
| Legacy-швы | core `Plugins\Legacy\*` + `LegacyRegistration` → Spi (interim); companion `…\Legacy\*` → `Internal\Legacy` | PLAN3.P08 удаляет до rc.1 | как в таблице |
| `Http\Controllers\Controller` | companions → `Illuminate\Routing\Controller` | каркас фазы | internalize |
| forum Data/Enums (22) | internalize (нет PHP API forum в 1.0) vs Api | критерий (1): потребителей нет | internalize |
| Agent SPI (D31) | `Agent`, `AgentHandler`, `TriggerPolicy`, `AgentTrigger`, `AgentReply` — стабы (эскиз); `AgentHandler::handle` без `SendMessageData` | D31 п.4; реализация PLAN3.P08.9 | стабы + `@see` PLAN3.P08.9 не писать в код (история плана в коде запрещена) |

Acceptance: (1) baseline содержит **только** строки, принадлежащие P04.5-удалению (в идеале — пусто): R2 = 0, R6 = 0, R5 = 0; (2) каждая строка
`classification-p04.tsv` item P04.4 выполнена или отклонена записью `D-P04-X*` (критерий); `$A/verdicts-P04.4.tsv` = финальные вердикты;
(3) 0 импортов `\Internal\` чужого пакета (R6) и `voice-message → attachments` только Spi; (4) examples/ работают на Api/Spi; (5) манифесты перегенерированы;
`composer check`, `test:packages`, `test:golden` зелёные; ревью full.

### P04.5 — docs, semver-policy, strict, reconciliation (implementation/medium)

1. Baseline: `tests/Arch/api-classification-baseline.json` пуст (`violations: []`) — иначе **стоп** (P04.4 не закрыт). Удалить файл и ветку
   `CHATOM_UPDATE_API_BASELINE` + сравнение с baseline в `ApiClassificationTest` → `expect($current)->toBe([])`.
2. `scripts/generate-api-reference.php --php-api` (§P04.5-docs) → `docs/reference/public-api.md`; `--check` в `composer check` (рядом с `generate:api-reference`).
3. `docs/reference/semver-policy.md` — таблица слоёв:

| Слой | Маркер | BREAKING (MAJOR) | MINOR |
|:--|:--|:--|:--|
| Application API | `#[Api]` | удалить/переименовать тип, метод, параметр (имена параметров — API), сузить параметр, расширить return, убрать case enum, сменить код ошибки/категорию | новый тип, метод в `#[Api]`-интерфейсе (приложения их не реализуют), параметр с default в конце, case enum, код ошибки |
| Extension SPI — implement | `#[Spi(kind: IMPLEMENT)]` | **любой** новый метод/абстрактный метод, новый параметр (даже с default), новый return type, сужение параметра | новый отдельный интерфейс (capability), новый опциональный интерфейс, который ядро проверяет `instanceof` |
| Extension SPI — call | `#[Spi(kind: CALL)]` | как Api | как Api; отдельная секция changelog |
| Wire | JSON Schema/OpenAPI | по версии схемы (PLAN3.P10) | — |
| Internal | `\Internal\` | нет обещания | — |

   + «SemVer обязывает с `1.0.0-rc.1`» (interim-SPI до этого меняются без алиасов, D16); Roave: `#\\Internal\\#` в baseline (E5).
4. `api-snapshot.md` → «PHP API manifest» (команды `generate-api-manifest.php`, `--check`, CI); `php-exports.md`, `public-surface.md`,
   `extension-points.md` — списки заменить ссылкой на `public-api.md` + описание слоёв; docs claim gate зелёный.
5. Reconciliation: `php $D/scripts/crosscheck-p04.php --final` → `unclassified=0 internal_leaks=0 foreign_internal=0`, пишет `$A/classification-final.tsv`
   (FQCN, layer, kind, since); сверка: каждая строка `classification-p04.tsv` → финальный вердикт или `D-P04-X*`.
6. Полный прогон фазы (Validation phase-level). Review light.

Playbook P04.5: `public-api.md --check` дрейфует между прогонами → сортировка/`\n` в генераторе; docs claim gate падает на удалённых ручных
списках → claim ссылается на удалённый текст → перенести claim на `public-api.md` (generated) или удалить claim с записью.

## 5 Решения дизайна

| ID | Развилка | Решение |
|:--|:--|:--|
| D-P04-01 | Порядок | P04.1 → P04.3 → P04.2 → P04.6 → P04.4 → P04.5 (механизм → ошибки (нужны DTO) → API → события/wire-mapper → SPI/узкое горлышко → strict) |
| D-P04-02 | Реализация гейта | Pest-тест + reflection + `nikic/php-parser` (имена, R6) + `phpstan/phpdoc-parser` (phpdoc); не PHPStan-правило: `@internal` PHPStan ограничен корневым namespace (E5), классификация атрибутами и владельцы по пакетам — вне модели PHPStan; фикстуры с эталонным выводом |
| D-P04-03 | Модуль атрибутов | `Chatom\Attributes` — 32-й модуль core (`CORE_MODULES`), по архитектуре §4; дополнение к D-P03-04 этим решением |
| D-P04-04 | Snapshot | `php-api.json` на пакет (types + platform) — единственный SemVer-снимок; заменяет `api-surface.snapshot.php` уже в P04.1; меняется только `generate-api-manifest.php`; CI — `test:api-manifest` |
| D-P04-05 | Эволюция SPI | IMPLEMENT: новый метод = MAJOR, расширение — новым интерфейсом (E1); абстрактные классы с default-методами для эволюции не используются; `#[Api]`-интерфейсы не для реализации приложением → новый метод = MINOR |
| D-P04-06 | Внешние типы в сигнатурах | Api: built-in, `Psr\`, `Carbon\CarbonInterface|CarbonImmutable`, `Illuminate\Contracts\`; Spi: + `Illuminate\`, `Symfony\Component\HttpFoundation\`; коллекции Laravel в Api запрещены (`list<View>`/`Page`) |
| D-P04-07 | Исключения | код — строка (`errorCode()`), `ErrorCategory` транспортно-нейтральна, одна карта category→HTTP в `Http\Internal`; companion-коды `<slug>.<code>` в своих enum; `ErrorRegistry`/`ProvidesErrorCode` удаляются; `Throwable`-классы Api могут быть не-final (иерархии для catch); суффикс `Exception` сохраняется |
| D-P04-08 | Форма методов | один DTO на метод (команды и запросы); `void` для delete/remove; в update `null` = не менять |
| D-P04-09 | Методы без входа | `Spaces::default()`, `Spaces::all()` — без DTO |
| D-P04-10 | Идентификаторы | `SpaceId`, `ChannelId`, `MessageId` (`final readonly`, `from(string|int)`, `equals`, `Stringable`) + `ActorRef`; `MemberId`/`PinId`/`ReactionId` не вводятся (ключи составные) |
| D-P04-11 | Акторы | `ActorRef{type,id}`, `ActorKind`, `ActorProvider` (per type, `resolveMany`, `recognizes`, `fromRequest`), `ActorDirectory` (Spi CALL), `ActorIdentity` удаляется; до P07.3 тип сохранённых строк = провайдер по `recognizes()` или `chatom.actors.default_type` |
| D-P04-12 | Документ | `Documents\ChatomDocument` → `Documents\Data\MessageDocument` (`#[Api]`) |
| D-P04-13 | HTTP и потребители | контроллеры core остаются на внутренних сервисах до P06/P10; companions, docs, tests, examples, scenario-runner — на Application API в P04.2 (без мостов, D16) |
| D-P04-14 | События | новый item P04.6: события несут views/ids/`ActorRef`; Resources сериализуют views (один mapper, D24); wire неизменен (golden) |
| D-P04-15 | Interim SPI | типы, которые заменяет фаза-владелец (P05–PLAN3.P10), классифицируются сейчас; SemVer обязывает с `1.0.0-rc.1` (D16/D28) |
| D-P04-16 | forum PHP API | Data/Enums forum → Internal; PHP API forum в 1.0 не предлагается (HTTP/wire) |
| D-P04-17 | Модели | вариант A (abstract Spi база + `Default<X>`) рекомендован; окончательно — P04.4 по критериям §4 |
| D-P04-18 | Baseline | shrink-only (update-режим запрещает рост); P04.5 удаляет файл и режим → strict |
| D-P04-19 | Маршрут | P04.6 — solo implementation/high, manual, review full; остальные маршруты P04 без изменений |
| D-P04-20 | Внутренние DTO | `SendMessageData`/`EditMessageData`/`CreateChannelData`/`QueryChannelsData` → `…\Internal\Data\*Input` (вход сервисов/HTTP до P06) |
| D-P04-21 | `since` | `'1.0'` для всех типов первой версии; новое после rc.1 — фактический `MAJOR.MINOR` |
| D-P04-22 | Docs | `docs/reference/public-api.md` генерируется `generate-api-reference.php --php-api` из манифестов; ручные списки удаляются |
| D-P04-23 | Фикстуры гейта | namespace `Chatom\Tests\Fixtures\Api\`, свой автозагрузчик теста, исключены из PHPStan/Pint/Rector |
| D-P04-24 | Отклонения frontier | каждое отклонение P04.2/P04.4 от нормативной таблицы/предложения — строка `D-P04-X<nn>` в Completion Notes (развилка, выбор, критерий) и в `$A/decisions-P04.md` |

## 6 Для последующих фаз

- P05: `Configuration\Config` — interim Spi CALL (C7); ключи `chatom.actors.{providers,user_model,default_type}` (P04.2) — вход typed section `Actors`.
- P06: `MessagePipe` (Spi IMPLEMENT), `SendContext` (Spi CALL), core pipes internal; `MessageSending{SendMessage}` заменяется стадией; внутренние `*Input` DTO.
- P07.3: колонки `<role>_type` → удалить `ActorRefs::fromStoredId()`/`chatom.actors.default_type`; `IdStrategy`/`IdStrategyResolver` interim.
- PLAN3.P08: `Plugins\Legacy\*`, `LegacyRegistration`, `ChatManager::extend`, `Documents\Contracts\Extension*`, `ExtensionTypeDefinition`, `ResolvedExtension` — заменяются
  registrar/nodes; `Agent*` стабы (PLAN3.P08.9); companion `*ErrorCode` регистрируются графом (уникальность уже тестом).
- PLAN3.P10: Resources сериализуют views (P04.6) → envelope/problem+json; `ErrorCategory` → статус, `errorCode()` → `code`; companion-коды с точкой.
- PLAN3.P12.5: Roave baseline `#\\Internal\\#`; манифест — источник проверки BC вместе с Roave.
- PLAN3.P13: `public-api.md` — часть reference.


## DA-01: два строго типизированных порта

Нормативные SPI declarations: `artifacts/P04-design/code/packages/core/src/Spaces/Contracts/{SpaceTransactions,SpaceDefinitions}.php`.
Публичный `afterCommit(SpaceId, Closure)` сохраняет space semantics; внутренний
`OperationTransactions::afterCommitOnConnection(string, Closure)` принимает уже разрешённый connection name.
ConnectionSpaceTransactions::afterCommit делегирует после `SpaceDefinitions::get($space)->connectionName()`;
OperationRunner вызывает afterCommitOnConnection. Все companions/outbox callers остаются на публичном afterCommit.
FakeDb worked example согласован, но acceptance дополнен загрузкой реального dual-port adapter с Laravel connection
и DatabaseTransactionsManager (outer commit, nested rollback, два соединения, space id отличается от connection name).
