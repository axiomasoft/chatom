# P05 — implementation dossier (дизайн 2026-09-27)

Нормативное приложение к `phases/P05/P05.md` и `P05.1`–`P05.5` по стандарту детализации (`plan.md` §Rules). Исполнитель читает:
свой item → §1 → §2 → нужные подразделы §3 → свою секцию §4 → §5 → `artifacts/P05-design/examples.md` (свой раздел) и `artifacts/P05-design/code/`.
Факты получены на коммите `18fdea8` (до P02) скриптом `artifacts/P05-design/scripts/p05-facts.php` и **спроецированы на имена после P04**
(файл → итоговый FQCN по `artifacts/P04-design/facts/inventory-final.tsv`; ключ config → итоговый ключ по правилам P02.3/P02.4/P02.5, P03 S02/X01/V02,
P04.2). Числа §3 — эталон формы; на реальном пост-P04 дереве исполнитель перегенерирует (`--tree=final`, §3.0) и работает по свежим строкам.

`D=plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P05-design`, `A=plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P05` (каталог исполнения,
создаётся в P05.1). Команды — от корня репозитория.

## 0 Self-check (тест самодостаточности)

| Вопрос | Ответ |
|:--|:--|
| Какие факты исполнитель ищет сам? | Нет. Каждое чтение конфига в `packages/*/src` с итоговым ключом, секцией, settings-классом и item — `$D/facts/config-reads.tsv` (157 строк; на пост-P04 дереве — `p05-facts.php --tree=final`); каждая запись конфига в тестах — `config-writes.tsv` (225) + готовый переписчик `$D/scripts/rewrite-test-config.php` (проверен: 203 замены в 90 файлах на текущем дереве, остальные 19 — ключи `forum.`/`voice.`, которые P02.5 переименует в `chatom-*` и переписчик их тоже покроет); каждый лист каждого config-файла → секция/settings — `config-leaves.tsv` (60, неразмеченных 0); биндинги — `bindings.tsv` (38) с целевым видом (§3.6); static state — `static-state.tsv` (2); лимиты и диапазоны — §3.4; готовый код ядра — `$D/code/**` (прогнан worked example, эталон `compiler-worked-example.out`); замены по файлам — `examples.md §P05.2-sections`/`§P05.3-companions`. |
| Какие решения остаются исполнителю? | Нет (§5 D-P05-01…18). Всё, что зависит от фактического результата P02–P04 (имена классов после `D-P04-X*`, точный список ключей `config/chatom.php`), берётся командой §3.0 и правилом «имя — фактическое, форма — из examples». |
| Чем доказывается готовность? | Validation items: `vendor/bin/pest tests/Unit/Configuration tests/Feature/Configuration`, `tests/Arch/NoRuntimeConfigTest.php` (P05.1–P05.3: baseline сужается; после P05.3 — строгий), `php scripts/generate-config-schema.php --check`, `tests/Arch/SafeDefaultsTest.php`, `tests/Arch/ContainerLifecycleTest.php`, `tests/Feature/Lifecycle/*`, `php scripts/generate-api-manifest.php --check`, `composer check`, `composer test:packages`, `composer test:golden`, consumer-матрица с `optimize` (P05.5). |

## 1 Окружение исполнения

- Как P04 (`research/P04-design.md §1`): `$PHP84` (контейнер PHP 8.4, P01), `$NODE24`; свой `vendor/` на worktree; тесты последовательно.
  Хост PHP 8.3 годится для read-only скриптов плана (`p05-facts.php`, `rewrite-test-config.php`, worked example).
- Порядок items (D-P05-01): **P05.1 → P05.2 → P05.3 → P05.4 → P05.5**, серия коммитов на item; после каждого — Validation item целиком.
- Рабочий каталог инструментов — `var/p05/` (игнорируется). Каталог исполнения `$A/` — факты `--tree=final` и заметки.
- Кэш определений в тестах пишется в `bootstrap/cache/chatom.php` скелета Testbench — каждый тест, создающий его, удаляет файл в `afterEach`
  (`app(DefinitionsLoader::class)->cache()->clear()`); иначе следующие тесты гидратируют чужой кэш — fingerprint это ловит, но файл-мусор
  искажает тест «без кэша».

## 2 Карта кода (что меняется и кем; имена после P04)

| Файл/каталог | Что сейчас (после P04) | Item |
|:--|:--|:--|
| `packages/core/src/Configuration/{Contracts,Data,Testing,Internal/{Services,Console,Sections,Settings}}/` | `Internal/Services/{ConfigurationCompiler,RuntimeDefinitions}.php`, `Config.php` (бывш. `Support\Config`, 313 строк статических геттеров, interim Spi CALL C7), `Exceptions/InvalidConfigurationException.php` | P05.1 (ядро), P05.2 (секции ядра), P05.3 (удаление `Config.php`) |
| `Configuration/Internal/Services/ConfigurationCompiler.php` (501 строка до P02) | `compile(array $config, …)`: `CORE_KEYS`/`assertCoreKeys`, `stringMap`, `compilePanels` (инстанцирует провайдеры, `materialize`, SQL-идентификаторы, alias/shared-storage), `CapabilityCompiler::compile`, `digest` | P05.1 → `build(CompiledSections, CompileContext)` (stage 2), P05.2 — только typed входы |
| `Configuration/Internal/Services/RuntimeDefinitions.php` (31 строка) | `spaces, channelTypes, extensions, capabilities, drivers, digest` | P05.1 (новая форма + interim-поля), P05.2 (итог — файл `$D/code/…`) |
| `packages/core/src/ChatomServiceProvider.php` | singleton `RuntimeDefinitions` через `ConfigurationCompiler::compile(config('chatom'))`; singletons реестров; `SignalRecorder`/`AuditRecorder` читают `config` в фабриках; publish `chatom-config`, `chatom-migrations` | P05.1 (loader, registrar, optimizes, команды), P05.2 (секции ядра), P05.5 (виды биндингов) |
| `packages/core/src/Plugins/LegacyRegistration.php` (P02.5) | `defaultDriver/channelType/extension/panel(space)/panelTables/panelModels/providedFeatures/…` | P05.1 `configSections()` |
| `packages/core/config/chatom.php` (440 строк до P02) | секции после P02–P04: `route actors table_names models ids drivers presence pagination spaces default_space migrations extra_data messages content_filters pipeline channel_types nodes idempotency operations` | P05.1 (`unsafe`), P05.2 (удалить `idempotency`, `messages.unsafe_unbounded`, комментарии «0 disables») |
| модели/сервисы/репозитории/пайпы/HTTP/команды ядра (71 чтение в 40 файлах, §3.1) | `Configuration\Config::*`, `config(...)`, `settingValue(…, default)` | P05.2 |
| `Spaces/{Space,SpaceRegistry,ChatSpaceProvider,SpaceTransaction}.php`, `Channels/ChannelTypeRegistry`, `Channels/…/ChannelTypeDefinition`, `Documents/Internal/Services/ExtensionRegistry`, `…/ExtensionTypeDefinition`, `Capabilities/{CapabilityRegistry,…}` | реестры с `register()`-мутацией; `Space` с fallback на `config()` в не-frozen ветках; `fromArray`/`fromConfig` | P05.2 (promoted-конструкторы для codec, `fromReader`, `withPresets`, `resolve(SettingsLookup)`) |
| `Http/Internal/Contract/HistoryCursor.php:77` | `App::make('config')->get('app.key')`, fallback `'chatom-cursor'` | P05.2 |
| `packages/webhooks/{config/chatom-webhooks.php,src/WebhooksConfig.php,src/**}` (P02.3) | статический `WebhooksConfig` (копия `Config::webhook*`); 16 чтений | P05.3 |
| `packages/attachments/{config/chatom-attachments.php,src/AttachmentsConfig.php,src/**}` (P02.4) | `AttachmentsConfig::disk()`, `settingValue('attachments.*')`, `config('chatom.drivers.storage')`, «0 = unbounded» | P05.3 |
| `packages/forum/{config/chatom-forum.php,src/**}` (P02.5) | 45 чтений `config('chatom-forum.*')` (30 из них — `space`), `ForumSpaceProvider` читает config внутри `space()` | P05.3 |
| `packages/voice-message/{config/chatom-voice-message.php,src/Internal/Probes/FfprobeAttachmentProbe.php}` | 3 чтения `chatom-voice-message.*` | P05.3 |
| `packages/{search,poll}/src/**` | `Config::paginationDefault/Max`, `Config::model('message')` | P05.3 |
| `packages/*/resources/contracts/config-schema.json`, `scripts/generate-config-schema.php`, `docs/reference/config-schema.md` | нет / рукописный справочник (230 строк) | P05.1 (механизм, core), P05.2/P05.3 (перегенерация), P05.4 (safety-раздел) |
| `tests/Arch/{NoRuntimeConfigTest,SafeDefaultsTest,ContainerLifecycleTest,ProviderRegistrationTest}.php` + fixtures | нет | P05.1, P05.4, P05.5, P05.5 |
| `tests/**` (225 записей config в 94 файлах) | `config([...])`/`config()->set`/`Config::set`/`$app['config']->set` после boot | P05.1 (переписчик) + P05.2 (idempotency-строки) |
| `Events/EventFamilyRegistry.php` | static-кэш `$byWire`/`$byFamily` | P05.5 |
| `ChatManager.php` | singleton с `Container` в конструкторе, кэш драйверов | P05.2 (`DriverSettings`), P05.5 (`scoped`) |
| `scripts/test-consumer-install.sh`, `tests/Consumer/smoke.php` | `config:cache` + smoke | P05.5 |
| `docs/guide/configuration.md`, `docs/reference/config-schema.md`, `docs/architecture/lifecycle.md` (новый), `docs/reference/php-exports.md` (генерир.) | рукописные | P05.1–P05.5 (каждый — свою часть) |

## 3 Предвычисленные факты

### 3.0 Воспроизведение

```bash
php $D/scripts/p05-facts.php                       # design-time (pre-P02 tree, projected): {"reads":157,"reads_by_item":{"?":6,"P05.2":62,"P05.3":89},…,"writes":225,"leaves":60,"unmapped_leaves":[],"bindings":38,"statics":2}
php $D/scripts/p05-facts.php --tree=final --out=$A/facts   # execution time, after P04 (keys/files already final)
php $D/facts/compiler-worked-example.php | diff - $D/facts/compiler-worked-example.out   # пусто
php $D/scripts/rewrite-test-config.php --dry-run   # список файлов и "total: N rewrites in M files (dry run)"
```
Выход `--tree=final` — те же колонки; `final_key` = `key`. Строки с `section=?` — не config (разбор §3.8).

### 3.1 Чтения конфига в `packages/*/src` (`config-reads.tsv`, 157 строк / 97 файлов)

| Пакет (до P02) | Строк | Item | Основные формы |
|:--|--:|:--|:--|
| core | 71 | P05.2 (65) + §3.8 (6) | `Config::table/model` 25, `Config::pagination*` 13, `config()` 20 (`Space` 6, `IdStrategyResolver` 2, `SpaceTransaction` 2, …), `Config::messagesMax*` 5, `Config::presenceTtl` 3, `settingValue` 3 |
| delivery → webhooks/core outbox | 16 | P05.3 | `Config::webhook*` 13 (после P02 — `WebhooksConfig::*`), `Config::table/model` 5 |
| forum | 45 | P05.3 | `config('forum.panel')` 30 → `chatom-forum.space`; прочие `chatom-forum.*` 10; `Config::idStrategy/model` 3; провайдер `['config']->get` 2 (в `register()` — после P02.5 через `LegacyRegistration`) |
| attachments | 11 | P05.3 | `settingValue('attachments.*')` 2, `config('chatom.drivers.storage')` 2, `Config::table/model` 2, `AttachmentsConfig::disk` 1, провайдер 3 (register/LegacyRegistration) |
| voice → voice-message | 5 | P05.3 | `config('voice.*')` 3 → `chatom-voice-message.*`; провайдер 2 (register) |
| search | 4 | P05.3 | `Config::pagination*` 2; провайдер 2 (register) |
| poll | 3 | P05.3 | `Config::model` 1; провайдер 2 (register) |
| presence | 2 | — | провайдер (register → `LegacyRegistration::defaultDriver`, P02.5) |

Чтения внутри `ServiceProvider::register()` и `LegacyRegistration` разрешены гейтом (§P05.1-gate); в таблице они есть, но их не переписывают.

### 3.2 Записи конфига в тестах (`config-writes.tsv`, 225 строк / 94 файла)

Ключи (до P02): `chatom.drivers` 71, `chatom.user` 40 (после P04.2 — `chatom.actors`), `chatom.messages` 30, `chatom.webhooks` 17, `chatom.attachments` 11,
`chatom.ids` 10, `chatom.pipeline` 7, `chatom.idempotency` 4, `forum.*` 15, `voice.*` 4, прочие 16. Контекст — все в теле тестов/хуков (после boot);
`defineEnvironment` в `tests/TestCase.php` пишет через `$config->set` до boot (не трогается переписчиком). Переписчик: `config([…'chatom…'])` →
`ChatomConfig::override([...])`, `config()->set`/`Config::set`/`$app['config']->set('chatom…')` → `ChatomConfig::set(...)`, импорт
`Chatom\Configuration\Testing\ChatomConfig`. Проверка на копии `tests/`: 203 замены / 90 файлов, `php -l` всех файлов — без ошибок, повторный
прогон — 0 замен (идемпотентен). `chatom.idempotency` — 4 строки удаляются вручную в P05.2 (D-P05-09).

### 3.3 Секции и settings (нормативно — `examples.md §P05.2-sections`, `§P05.3-companions`)

Ядро: 15 секций (`Route, Actors, Storage, Ids, ExtraData, Migrations, Drivers, Presence, Pagination, Spaces, Messages, ContentFilters, Pipeline,
ChannelTypes, Nodes, Operations` + `Unsafe` из P05.1 = 17 классов секций). Публичные settings (`Chatom\Configuration\Data\*`, `#[Spi(CALL)]`):
`StorageSettings`, `IdStrategySettings`, `DriverSettings`, `PaginationLimits` — их читают companions (`config-reads.tsv`: forum/poll/attachments/webhooks
модели и id-стратегия, attachments драйвер storage, search пагинация). Остальные — `Internal\Settings\*`.
Companions: webhooks 2 секции (`WebhooksSection`, `WebhookStorageSection`), attachments 2 (`AttachmentsSection`, `AttachmentStorageSection`),
forum 3 (`ForumSection`, `ForumModerationSection`, `ForumContentLimitsSection`), voice-message 2 (`VoiceProbeSection`, `VoiceWaveformSection`).
Полнота: `config-leaves.tsv` — у каждого из 60 листов есть секция (`unmapped_leaves: []`); листы P02–P04 (`chatom-webhooks.{enabled,table_names,models}`,
`chatom-attachments.{table_names,models}`, `chatom.actors.default_type`, `chatom.unsafe.*`, `chatom.messages.unsafe_unbounded`,
`chatom-attachments.unsafe_unbounded`) покрыты таблицами examples.

### 3.4 Лимиты: было → стало (нормативно; P05.2/P05.3 реализуют, P05.4 проверяет гейтом)

| Ключ (итоговый) | Default | Было | Стало (диапазон) | Снятие лимита |
|:--|--:|:--|:--|:--|
| `chatom.messages.max_length` | 4000 | `0` = off | 1..100000 | `chatom.messages.unsafe_unbounded` |
| `chatom.messages.max_nodes` | 5000 | `0` = off | 1..100000 | то же |
| `chatom.messages.max_content_bytes` | 65536 | `0` = off (и HTTP-правило снималось) | 256..16777216 | то же |
| `chatom.messages.max_depth` | 64 | `0` = off | 1..64 | то же |
| `chatom.pagination.default_limit` / `max_limit` | 50 / 100 | не проверялись | 1..1000, default ≤ max | — |
| `chatom.presence.heartbeat_ttl` / `typing_ttl` | 30 / 5 | не проверялись | 1..3600 / 1..600 | — |
| `chatom-webhooks.timeout` | 10 | `(int)` | 1..120 | — |
| `chatom-webhooks.lease_seconds` | 40 | runtime-исключение при `lease ≤ timeout` | 2..3600 и > timeout (compile) | — |
| `chatom-webhooks.max_attempts` | 5 | `(int)` | 1..100 | — |
| `chatom-webhooks.backoff` | [10,30,60,300] | `[]` → 0 с | непустой, каждый 1..86400 | — |
| `chatom-webhooks.disable_after_failures` | 10 | `(int)` | 1..1000 | — |
| `chatom-webhooks.retention_days` | 30 | `(int)` | 1..3650 | — |
| `chatom-webhooks.replay_window_seconds` | 300 | `(int)` | 1..3600 | — |
| `chatom-webhooks.rotation_window_seconds` | 86400 | `(int)` | 60..2592000 | — |
| `chatom-webhooks.max_redirects` | 3 | `(int)` | 0..10 (0 = строже всего, `ZERO_IS_STRICTEST`) | — |
| `chatom-webhooks.max_body_bytes` | 262144 | `(int)` | 1024..16777216 | — |
| `chatom-attachments.max_size.<default\|type>` | 26214400 | `0` = off | 1..10737418240 | `chatom-attachments.unsafe_unbounded` |
| `chatom-voice-message.probe.timeout_seconds` | 15.0 | `max(0.05, min(15, v))` молча | 0.05..15.0 (ошибка вне) | — |
| `chatom-voice-message.waveform.peaks` | 64 | `max(1, v)` молча | 1..1024 | — |
| `chatom-voice-message.waveform.max_seconds` | 300 | `min(300, max(1, v))` молча | 1..300 | — |
| `chatom-forum.moderation.default_trust_level` | 100 | `(int)` | 0..1000 | — |
| `chatom-forum.moderation.content_limits.below_trust_level` | 10 | `(int)` | 0..1000 | — |

Код, который трактовал `0` как «выключено» (удаляется в P05.2/P05.3): `DocumentValidator.php:147,244,262`, `NormalizeContent.php:32`,
`SendMessageRequest.php:66`, `EditMessageRequest.php:97`, `ValidateAttachments.php:61` (после P02.4 — attachments), `AttachmentService.php:226`,
`UploadAttachmentRequest.php:29,49`, `Config::webhookBackoff` (`[] → 0`). Молчаливые clamp'ы voice (`FfprobeAttachmentProbe.php:204,260,299`) →
значение из settings без clamp (диапазон гарантирован компиляцией; константы `MAX_WAVEFORM_SECONDS`/`TIMEOUT_SECONDS` становятся `max` секции).

### 3.5 Nullable-переключатели (политика, не safety-лимит)

`chatom-forum.moderation.new_member_trust_level` (null = как default), `…content_limits.max_links`, `…max_mentions` (null = проверка выключена),
`chatom.actors.user_model` (null = `auth.providers.users.model`), `chatom-forum.connection` (null = `database.default`), `chatom-attachments.disk`
(null = диск приложения), `chatom.migrations.path` (null = `database_path('migrations')`). В `SafeDefaultsTest::NULLABLE_TOGGLES` — только
числовые (первые три); остальные не числовые.

### 3.6 Биндинги (`bindings.tsv`, 38) → целевой вид (P05.5)

| Абстракция (после P04) | Сейчас | Цель | Почему |
|:--|:--|:--|:--|
| `RuntimeDefinitions` | singleton (compile) | singleton (`DefinitionsLoader::load()`) | неизменяемо |
| `SpaceRegistry`, `CapabilityRegistry` | singleton | singleton (из definitions) | неизменяемо |
| `ChannelTypeRegistry`, `ExtensionRegistry` | singleton | `bind` через `SectionRegistrar` (settings) | settings резолвятся из одного singleton |
| `ChatManager` | singleton, `Container` в конструкторе, кэш драйверов | **scoped** | кэш на жизненный цикл; контейнер песочницы Octane |
| `IdStrategyResolver` | singleton | **bind** | без состояния; зависит от settings |
| `SignalRecorder`, `AuditRecorder`, `Signals`, `Audits`, `ProjectionRepairRegistry`, `$abstract`-репейры (:255) | singleton | singleton | проверить конструкторы тестом (без запрещённых типов) |
| репозитории, `OutboundEventSink`, `OperationReceiptStore`, `RecoveryReader`, `AttachmentProbe`, `PresenceStore`, `PushDriver`, `DnsResolver` | bind | bind | — |
| `extend(type: …)` (6), `when(DatabaseAuditRecorder)` | — | без изменений | регистрация драйверов/контекстная зависимость |
| settings-классы (≈30) | — | `bind` (`SectionRegistrar`) | — |
| `EventFamilyRegistry` | статические методы | singleton (instance) | static state запрещён (research/02 §1.6) |
| `Chatom` (+alias `chatom`) | singleton | **scoped** | транзитивно держит `RealtimeApi → TypingService → ChatManager` и `PresenceStore`; иначе scope-reset не освобождает состояние |
| `DefinitionsLoader`, `SpaceDefinitions`, `Authorizer`, `ChannelPolicies`, `SpaceTransactions` | singleton | **bind** | захват контейнера напрямую или через адаптеры; определения/политики/транзакции резолвятся для текущего lifecycle |

**Уточнение P05.5, 2026-09-29 (разрешено владельцем):** дополнительные биндинги выше получены из фактического дерева, а не из снимка P04.
Daemon-тест воспроизвёл presence первого job через singleton `Chatom`; запрет singleton → scoped проверяется обходом графа объектов.
`EventFamilyRegistry::withDefaults()` — stateless-фабрика прежней таблицы; остальные методы — instance.
Статическая сигнатура `EventEnvelope::wrap()` сохранена: реестр получается из текущего контейнера на границе статического вызова, без кэша.

### 3.7 Static state (`static-state.tsv`)

Исходный снимок содержал 2 строки `EventFamilyRegistry`. На актуальном дереве P05.5 обнаружены также 3 static-свойства
`testkit/Internal/Services/IsolatedSpaceDatabase`. Они перенесены в `IsolatedSpaceResources`, принадлежащий текущему приложению.
Статические register/forget/tearDown сохраняют сигнатуры и делегируют cleanup этому владельцу; tracker переживает config/scope-reset,
но не переносится между приложениями. Правило отсутствия static-свойств охватывает все `packages/*/src`.
`ServiceProvider::$optimizeCommands` — фреймворк, не наш код.

### 3.8 Не-config строки `config-reads.tsv` (`section=?`) и прочие фреймворк-чтения

| Строка | Разбор |
|:--|:--|
| `ChatomServiceProvider:94` `config('chatom', [])` | заменяется `DefinitionsLoader` (P05.1) |
| `ChatomServiceProvider:95` `chatom-attachments.installed` | удалён в P02.4 (`providedFeatures`) — на пост-P04 дереве строки нет |
| `HistoryCursor:77` `app.key` | P05.2: ключ шифратора (`examples §P05.2`, D-P05-11) |
| `Space:590` `config("chatom.{$key}")` (fallback `settingValue`) | P05.2: fallback удаляется, typed default у вызывающего |
| `SpaceRegistry:43` `config('chatom', [])` | P05.2: удаляется (реестр только из `build()`) |
| `EnforceRateLimit:50` `settingValue('slow_mode')` | не config: override пространства; без изменений |
| `SpaceMigrationsCommand:34` (строка сообщения с `config('chatom.panels')`) | ложное срабатывание regex (литерал в тексте) — парсерный гейт его не видит; текст сообщения P03 уже заменил на `spaces` |
| `database.default`/`database.connections`/`auth.providers.users.model` | `CompileContext` (loader) / `DB::connection()`/`DB::getDefaultConnection()` (examples §P05.2) |

### 3.9 VERIFY-AT-EXEC

| Факт | Команда | Реакция |
|:--|:--|:--|
| Сигнатура конструктора `InvalidConfigurationException` после P04.3 | `sed -n '1,80p' packages/core/src/Configuration/Exceptions/InvalidConfigurationException.php` | `fromProblems` вызывает тот же конструктор, что существующие фабрики (examples §P05.1-exception) |
| Точный список ключей `config/chatom.php` после P04 | `grep -oE "^    '[a-z_]+' =>" packages/core/config/chatom.php` | `LegacyRawSection::KEYS` = этот список минус `unsafe` |
| Имена классов после P04.4 (`D-P04-X*`) | `cat artifacts/P04/decisions-P04.md`; `php $D/scripts/p05-facts.php --tree=final --out=$A/facts` | брать фактические имена; форма кода — из examples |
| Таблица `jobs` в Testbench | в `QueueLifecycleTest`: `$this->loadLaravelMigrations()` + `expect(Schema::hasTable('jobs'))->toBeTrue()` | false → `$this->artisan('migrate', ['--path' => Orchestra\Testbench\laravel_migration_path(), '--realpath' => true])`; всё ещё false → стоп и эскалация (не `sync`-очередь) |
| Golden-курсоры | `composer test:golden` после P05.2 | ключ HMAC идентичен для `base64:`-ключей (TestCase ставит `base64:…`) → golden неизменен; diff в `*_cursor` → стоп, проверить, что `HistoryCursor::secret()` = `'base64:'.base64_encode($encrypter->getKey())` |
| `ServiceProvider::publishableGroups()` / `Artisan::all()` на Laravel 12/13 | `$PHP84 php -r` в Testbench-тесте (`ProviderRegistrationTest`) | метод отсутствует → читать `ServiceProvider::$publishGroups` (public static) |

## 4 Runbooks и playbooks (все items — implementation)

### P05.1 — SPI, компилятор, кэш, loader, тестовый помощник, гейт (implementation/high, review full)

1. `mkdir -p $A && php $D/scripts/p05-facts.php --tree=final --out=$A/facts` → JSON-сводка; `unmapped_leaves: []` (иначе — новый ключ после P04:
   дописать префикс в `SETTINGS_MAP` скрипта и строку в таблицу секций своего item; это синхронизация, не решение).
2. Скопировать файлы `examples.md §P05.1-files` из `$D/code` (`cp -r $D/code/packages/core/src/Configuration/. packages/core/src/Configuration/`),
   затем **удалить** из скопированного `Internal/Sections/MessagesSection.php` и `Internal/Settings/MessageLimits.php` (это P05.2).
   `RuntimeDefinitions.php` — перезаписывает прежний; добавить interim-поля (§P05.1-interim).
3. `InvalidConfigurationException::fromProblems()`/`problems()` (§P05.1-exception).
4. `ConfigurationCompiler`: `compile()` → `build(CompiledSections, CompileContext)` по §P05.1-interim (+ `LegacyRawSection`/`LegacyRawConfig` в
   `Internal/Sections`, `Internal/Settings`); удалить `CORE_KEYS`/`assertCoreKeys()`/`defaultConnection()`.
5. Провайдер (§P05.1-provider): `CONFIG_SECTIONS = [UnsafeSection::class, LegacyRawSection::class]`, `SectionRegistrar::register`, loader-singleton,
   команды, `optimizes`; `LegacyRegistration::configSections()`; `config/chatom.php` += `unsafe`.
6. `$PHP84 vendor/bin/pest tests/Unit/ConfigurationCompilerTest.php` → адаптировать существующие кейсы: каждый вызов
   `ConfigurationCompiler::compile($config)` → `(new SectionCompiler)->compile([new LegacyRawSection, new UnsafeSection], ['chatom' => $config], $ctx)` +
   `ConfigurationCompiler::build(...)` (хелпер в файле теста); ожидаемые тексты ошибок прежние, кроме «Unknown chatom core config key [x]» →
   `chatom.x: unknown key` (`problems()`).
7. Тесты §P05.1-tests; `php $D/facts/compiler-worked-example.php | diff - $D/facts/compiler-worked-example.out` → пусто.
8. Переписчик тестов: `php $D/scripts/rewrite-test-config.php` → «total: N rewrites in M files» (N ≈ 222 после P02.5); `$PHP84 vendor/bin/pint --dirty`.
9. `scripts/generate-config-schema.php` (§P05.1-schema) + `composer.json` `scripts.test:config-schema` + включение в `check`; сгенерировать core
   (`LegacyRawSection` даёт записи `type: array` для ключей ядра — P05.2 заменит их типизированными); маркеры в `docs/reference/config-schema.md`.
10. Гейт §P05.1-gate: файл теста, фикстуры, `expected.txt`; seed baseline (`SEED_NO_RUNTIME_CONFIG_BASELINE=1`).
11. Docs: `docs/guide/configuration.md` — раздел «Compiled configuration» (закрытые ключи, одна ошибка со всеми проблемами, `chatom:optimize`/`optimize`,
    `ChatomConfig` в тестах); `php scripts/docs-claim-gate.php` → OK.
12. Манифест API: `$PHP84 php scripts/generate-api-manifest.php` (новые Api/Spi типы) → `--check` exit 0.
13. Validation item целиком.

### P05.2 — секции ядра, удаление `Configuration\Config` (implementation/high, review light)

1. Скопировать `MessagesSection`/`MessageLimits` из `$D/code`; создать остальные секции/settings по таблице §P05.2-sections (одна пара на коммит
   не требуется — один коммит «core sections»).
2. `CONFIG_SECTIONS` ядра = 17 классов (§3.3) — `LegacyRawSection`/`LegacyRawConfig` удалить; `ConfigurationCompiler::build()` читает только typed
   settings; `RuntimeDefinitions` — итоговая форма (`$D/code`), interim-поля удалить; `ChannelTypeRegistry`/`ExtensionRegistry` — settings.
3. Реестры и определения — promoted-конструкторы, `fromReader`, `withPresets` (§P05.2 «Реестры», «карты определений»); `ChatSpaceProvider::resolve(SettingsLookup)`.
4. Пройти строки `$A/facts/config-reads.tsv` с `item=P05.2` сверху вниз и применить замену из таблицы «Прочие точечные замены» (каждая строка —
   ровно одна форма таблицы). После — `grep -c "P05.2" <(php $D/scripts/p05-facts.php --tree=final --out=var/p05/facts && cat var/p05/facts/config-reads.tsv)` →
   остаются только строки в `register()`/`LegacyRegistration`/`DefinitionsLoader` (разрешены).
5. `packages/core/src/Configuration/Config.php` остаётся до P05.3 (его вызывают companions: attachments 2, forum 2, poll 1, search 1, webhooks 6 —
   `classification-p04.tsv`); P05.2 убирает все вызовы из `packages/core/src` (`git grep -n "Config::" -- packages/core/src | grep -v "ChatomConfig::"` → пусто)
   и удаляет из `Config.php` геттеры, которые больше никто не вызывает (`git grep -n "Config::<getter>"` → пусто).
6. `config/chatom.php` (§P05.2 before/after), idempotency-строки тестов, docs `channels-and-messages.md:177`.
7. `UPDATE_NO_RUNTIME_CONFIG_BASELINE=1 $PHP84 vendor/bin/pest tests/Arch/NoRuntimeConfigTest.php` → baseline без строк `packages/core/…` кроме companions.
8. `php scripts/generate-config-schema.php` → core `config-schema.json` типизирован; docs перегенерированы.
9. Validation item.

### P05.3 — секции companions (implementation/medium, review light)

1. По таблице §P05.3-companions — секции/settings в каждом пакете; `CONFIG_SECTIONS` + `LegacyRegistration::configSections()` в `register()`.
2. Пройти `$A/facts/config-reads.tsv` `item=P05.3` (перегенерировать после P05.2) — замены по §P05.3; удалить `WebhooksConfig`, `AttachmentsConfig`
   и `packages/core/src/Configuration/Config.php` (`git grep -n "Configuration\\\\Config\b" -- packages tests docs` → пусто).
3. `ForumSpaceProvider::space()` (§P05.3). Проверка «space ≠ default» переезжает в `ForumSection` (compile): фабрика
   `ForumSpaceMisconfiguredException::sharesDefaultSpace()` удаляется, класс остаётся (runtime-фабрика `sharedCompanionTable()` в
   `ForumCompanionContext`). `ForumSpaceFailFastTest` (бывш. `ForumPanelFailFastTest`) и кейс `ForumPollIntegrityTest:80`, ожидавший
   `sharesDefault…`, переписываются на `InvalidConfigurationException` с проблемой `chatom-forum.space: must name a dedicated space, not "default"`
   (кейс :80 — сверить, какую фабрику он ждёт: `sharedCompanionTable` остаётся без изменений).
4. Publish-теги `chatom-<pkg>-config` для 4 пакетов.
5. Гейт строгий: удалить `tests/Arch/no-runtime-config-baseline.json`, ветки seed/update; `expect($actual)->toBe([])`.
6. `php scripts/generate-config-schema.php` → 4 новых `config-schema.json`; docs.
7. Validation item.

### P05.4 — safe defaults: гейт, production guard, doctor, docs (implementation/high, review light)

1. `tests/Arch/SafeDefaultsTest.php` + фикстура (§P05.4-safety) → зелёный; негативный контроль — ровно 5 строк.
2. Проверка `Space::setting()` в `build()` (ядро) и `AttachmentSettings::maxSizeFor/allowedTypesFor` (attachments) — §P05.4.
3. `tests/Feature/Configuration/ProductionGuardTest.php` (кейсы 1–5).
4. Doctor `CFG-UNSAFE-001` (`ConfigurationDiagnostics`) + кейс (4).
5. Docs: `docs/reference/config-schema.md` рукописный раздел «Safety» (таблица §3.4 колонками «Key | Range | Lift with»; production guard;
   `CHATOM_ALLOW_UNSAFE`); `docs/guide/configuration.md` — ссылка; `php scripts/docs-claim-gate.php` → OK.
6. Validation item.

### P05.5 — lifecycle, static state, leakage, кэш-комбинации, провайдеры (implementation/high, review full)

1. `ChatManager` → `scoped`; `IdStrategyResolver` → `bind`; `EventFamilyRegistry` → instance singleton (§P05.5-lifecycle).
2. `tests/Arch/ContainerLifecycleTest.php` (правила биндингов + static state) с негативными фикстурами.
3. `tests/Feature/Lifecycle/{HttpLifecycleTest,QueueLifecycleTest,QueueRestartTest}.php`.
4. `tests/Arch/ProviderRegistrationTest.php` (G-04).
5. `scripts/test-consumer-install.sh` + `tests/Consumer/smoke.php` (diff §P05.5); прогон матрицы (все строки `tests/Consumer/matrix.json` с
   `expect: green`, sqlite; pgsql-строка — при доступном сервисе, иначе в Completion Notes `pgsql: not run (no service)`).
6. `docs/architecture/lifecycle.md` (правила биндингов §P05.5, таблица §3.6, «Octane smoke — PLAN3.P14»); docs claim gate.
7. Validation item + Independent review.

### Failure playbook (все items)

| Симптом | Причина | Реакция |
|:--|:--|:--|
| Boot тестов падает `chatom.<x>: unknown key` | ключ config, который никто не читает (новый после P04 или опечатка) | P05.1: добавить ключ в `LegacyRawSection::KEYS`; P05.2/P05.3: ключ обязан читаться секцией из таблицы — если его нет в таблицах examples, это пропуск дизайна → стоп, эскалация |
| Тест ожидает поведение от `config([...])`, а оно не меняется | запись после boot без `ChatomConfig` (переписчик не распознал форму: переменная-ключ, `Arr::set`, `tap`) | заменить вызов вручную на `ChatomConfig::set/override`; добавить форму в отчёт Completion Notes |
| `LogicException … is not promoted; the object cannot be cached` при `chatom:optimize`/codec-тесте | класс в `RuntimeDefinitions` с непромотированным параметром или вычисляемым свойством | сделать параметр promoted; вычисляемое свойство → метод; повторить |
| `LogicException … round trip` при записи кэша | объект с приватным состоянием вне конструктора / enum без `BackedEnum` | как выше; enum — backed |
| Рекурсия/`Maximum function nesting` при resolve settings | секция или провайдер пространства резолвит settings из контейнера во время компиляции | читать только через `ConfigReader`/`SettingsLookup` (`$this->settings()`), не `app()` |
| `UnknownSpaceConnectionException` теперь при boot, а тест ждал при send | проверка соединения перенесена в compile (контекст `connections`) | тест: ожидать `InvalidConfigurationException` при `ChatomConfig::set(...)`/resolve с той же подстрокой сообщения |
| `NoRuntimeConfigTest` нашёл строку в файле, не упомянутом в `config-reads.tsv` | форма, которую regex-скрипт не видит (например `config()->get`) | переписать по таблице формы; строка в Completion Notes |
| golden diff вне `*_cursor` | P05 не меняет wire — регрессия | стоп: найти изменение поведения (скорее всего лимит/пагинация по умолчанию) и вернуть прежнее значение по умолчанию |
| PHPStan: `class-string<T>` generics в `ConfigReader` | уровень 6 не выводит T из `className()` | аннотации как в `$D/code`; не добавлять ignore — сообщить при повторе |
| `queue:work` в тесте висит | нет `--stop-when-empty` или очередь не `database` | параметры из §P05.5; таймаут теста 30 с |
| consumer-строка красная только под `optimize` | `view:cache`/`route:cache` пакета | `php artisan route:cache` отдельно для диагностики; маршруты-closure в пакете запрещены — перевести на контроллер; иначе стоп и эскалация |
| Smoke одинаков, но нет digest/success-строки | Laravel exception handler может вернуть exit 0 для необработанного исключения | smoke ловит Throwable и возвращает 1; скрипт требует success/digest/settings до записи receipt. Actor-фикстура core-only наследует модель User, распознаваемую штатным провайдером; typed config не меняется после boot. |
| Любое изменение публичного типа не из этого досье | — | стоп и эскалация (SemVer-поверхность) |

## 5 Решения дизайна

| ID | Развилка | Решение |
|:--|:--|:--|
| D-P05-01 | Порядок | P05.1 → P05.2 → P05.3 → P05.4 → P05.5 (механизм → ядро → companions → гейт безопасности над готовыми схемами → lifecycle/кэш-комбинации). Нумерация совпадает с порядком. |
| D-P05-02 | SPI секции | `ConfigSection{key(), settingsClass(), compile(ConfigReader): object}` (Spi IMPLEMENT) + `ConfigReader` (интерфейс, Spi CALL) + `CompileContext` (Spi CALL) + `SettingsLookup` (Spi CALL); реализация ридера — Internal. Секция без зависимостей конструктора и без I/O. |
| D-P05-03 | Схема | Нет отдельного `schema()`: схема записывается ридером при компиляции; генерируется `config-schema.json` на пакет (SemVer-поверхность config) и таблица docs; CI `--check`. |
| D-P05-04 | Закрытые ключи | Каждый лист каждого config-корня, который читает хотя бы одна секция, должен быть прочитан; неизвестный узел — одна проблема на верхнем неизвестном узле + подсказка по Levenshtein ≤ 3; `extra`/вендор-ключей нет. Карты `each()` — container-узлы (вложенные ключи проверяются). |
| D-P05-05 | Кэш | `bootstrap/cache/chatom.php` (var_export массивов скаляров, codec promoted-конструкторов), fingerprint = sha256(config roots + классы секций + `CompileContext`); несовпадение → компиляция как без кэша; `chatom:optimize`/`chatom:clear` через `optimizes()`; запись атомарна, round-trip проверяется до записи. |
| D-P05-06 | Space-провайдеры и settings | `ChatSpaceProvider::resolve(SettingsLookup)` + `protected settings()`; абстрактный `space(Space)` не меняется (реализации приложений не ломаются). |
| D-P05-07 | Регистрация секций companions до PLAN3.P08 | `LegacyRegistration::configSections()` → `SectionRegistrar` (container tag `chatom.config-sections` + `bind` settings); PLAN3.P08 заменяет на `PluginRegistrar::config()`. Список секций пакета — константа `CONFIG_SECTIONS` провайдера (её же читает генератор схемы). |
| D-P05-08 | Тесты, меняющие config после boot | `Chatom\Configuration\Testing\ChatomConfig::{override,set}` (`#[Api]`, полезно и приложениям) = запись config + `DefinitionsReset`; массовая замена — `rewrite-test-config.php`. |
| D-P05-09 | `chatom.idempotency.{store,ttl}` | удалить: не читаются кодом (`git grep` в `packages/*/src` пусто), docs прямо говорят, что не влияют (D16 — без мостов). |
| D-P05-10 | Unsafe | `unsafe_unbounded` на группу лимитов (`chatom.messages`, `chatom-attachments`), читается `unsafeBool()`; в production — ошибка компиляции без `chatom.unsafe.allow_in_production` (`CHATOM_ALLOW_UNSAFE`); `0` больше не выключает ни один лимит. |
| D-P05-11 | `HistoryCursor` | HMAC-ключ = `'base64:'.base64_encode(encrypter->getKey())` (идентичен `app.key` для стандартных ключей → курсоры/golden неизменны); fallback `'chatom-cursor'` удалён (нет ключа → `MissingAppKeyException`). |
| D-P05-12 | Виды биндингов | §3.6: singleton — только неизменяемое; `ChatManager` scoped; `IdStrategyResolver` bind; settings — bind из одного singleton `RuntimeDefinitions`. |
| D-P05-13 | Модели и статические контексты | Eloquent-модели и static-методы получают settings через `Container::getInstance()->make(Settings::class)` (хелпер `chatomSettings()` в `HasChatomKey`); `config()` там запрещён. |
| D-P05-14 | Классы settings | `final readonly`, все параметры promoted; публичные (читают companions) — `Chatom\Configuration\Data\*` `#[Spi(CALL)]`: `StorageSettings`, `IdStrategySettings`, `DriverSettings`, `PaginationLimits`; прочие — `Internal\Settings\*`; companions — `Chatom\<Pkg>\Internal\{Sections,Settings}\*`. |
| D-P05-15 | Лимиты | таблица §3.4 нормативна; молчаливые clamp'ы заменены ошибкой компиляции. |
| D-P05-16 | Queue-leakage | доказывается daemon-воркером (`queue:work --stop-when-empty --max-jobs=2`, database queue), не `sync`/`--once` (E2). |
| D-P05-17 | Кэш-комбинации | доказываются consumer-матрицей (реальное приложение, `optimize` → smoke → `optimize:clear`, digest равен), не in-process Testbench (E4). |
| D-P05-19 | Уточнение lifecycle при исполнении (2026-09-29, принято владельцем) | `Chatom` scoped из-за транзитивного захвата драйверов; контейнерные адаптеры и loader bind; testkit resource owner принадлежит приложению и переживает config/scope-reset; static entrypoints без static state. Арх-гейт запрещает singleton → scoped, daemon/HTTP тесты вызывают публичный фасад. |
| D-P05-18 | Маршруты items | без изменений §3 Routing: P05.1 solo impl/high full; B05-B = P05.2 (impl/high) + P05.3 (impl/medium) + P05.4 (impl/high), review light, порядок .2 → .3 → .4; P05.5 solo impl/high full. |

## 6 Для последующих фаз

- P06: `PipelineSettings` — interim (граф стадий заменяет список FQCN); компилятор графа использует тот же `SectionCompiler`/codec и кладёт
  скомпилированный граф в `RuntimeDefinitions` (новое promoted-поле); проверка обязательных стадий переезжает в граф.
- P07: `StorageSettings`/`IdStrategySettings`/`ExtraDataSettings`/`MigrationSettings` — вход `SpaceSchema`; `ChatomSchema::extraData()` (static,
  `Container`) заменяется шагами схемы; collision-проверки используют `CompileContext::$connections`.
- PLAN3.P08: `LegacyRegistration::configSections()` → `PluginRegistrar::config(ConfigSection)`; `CONFIG_SECTIONS` провайдеров → манифест плагина;
  `ChannelTypeRegistry`/`ExtensionRegistry` как settings — заменяются графом узлов/типов (тот же codec).
- PLAN3.P09.1: `EgressPolicy` добавляется в `WebhooksSection` (новые ключи `chatom-webhooks.egress.*`, `config-schema.json` растёт — MINOR).
- PLAN3.P13: `docs/reference/config-schema.md` генерируется (P05); reference-генераторы PLAN3.P13 его переиспользуют.
- PLAN3.P14: реальный Octane smoke (правила §P05.5 — вход).
