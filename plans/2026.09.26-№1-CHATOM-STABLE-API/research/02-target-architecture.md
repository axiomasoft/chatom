# R2 — Целевая архитектура Chatom 1.0

Статус: **норма** — решения приняты 2026-09-26 (`decisions/D16–D30`, `brief/01-owner-decisions.md`).
При расхождении этого файла с D# побеждает D#. P00.5 переносит его в `root/architecture.md`.

> **Карта решений.** D16 совместимость (нет) · D17 vendor `axiomasoft` (Composer и npm) ·
> D18 PHP ^8.4, Laravel ^12|^13 · D19 PostgreSQL 17/18, MySQL 8.4/9.7, SQLite dev · D20 топология ·
> D21 feature modules · D22 namespace `Chatom\` · D23 `Space` и glossary · D24 DTO views ·
> D25 schema via Laravel migrations journal · D26 CloudEvents/Standard Webhooks/problem+json ·
> D27 JS колоцирован · D28 split repos + lockstep · D29 forum в 1.0 · D30 React для core ·
> D31 типизированные акторы + Agent SPI (боты-участники).

## 1. Принципы (сквозные, проверяемые)

1. **Core ничего не знает о companions.** Ни import, ни имени таблицы, ни ключа config, ни строки
   в документации core о конкретном companion. Companion подключается только через SPI.
2. **Один пакет — один владелец.** FQCN, таблица, config-ключ, publish-tag, artisan-команда,
   npm-подпуть, wire `type` события однозначно определяют пакет-владельца (машинная проверка).
3. **Пакет самодостаточен:** `composer.json` + (опционально) `package.json` + `src/` + `js/` +
   `config/` + `database/` + `resources/` + `tests/` + `README.md`; `composer test` и `pnpm test`
   запускаются из каталога пакета и проходят без остальных companions.
4. **Публичное — только объявленное.** Каждый публичный тип классифицирован атрибутом:
   `#[Api]` (Application API), `#[Spi]` (Extension SPI), иначе internal. Wire — отдельный
   контракт (JSON Schema/OpenAPI), версионируется отдельно.
5. **Инварианты не конфигурируются.** Безопасность, транзакционность, outbox-запись,
   авторизация — не удаляются config-ом; расширение — через именованные якоря.
6. **Всё компилируется при boot/optimize, исполняется из immutable снимка.** Никакого
   `config()` в runtime-пути, никаких static mutable кэшей.
7. **Схема детерминирована.** Выпущенный шаг схемы не меняется никогда; новая форма = новый шаг.
8. **Стандарты вместо изобретений** там, где стандарт есть: Standard Webhooks, CloudEvents-
   совместимый envelope, OpenAPI 3.1, JSON Schema 2020-12, SemVer.
9. **Никаких алиасов/deprecated-мостов до 1.0** (нет потребителей). После 1.0 — строгий SemVer.

## 2. Пакеты и граф зависимостей

```text
axiomasoft/chatom                 core engine: spaces, channels, members, messages, reactions,
  (packages/core)                 pins, mentions, read state, message documents + extension SPI,
                                  operations/idempotency, transactional outbox + relay contract,
                                  authorization, HTTP API, realtime/broadcast CONTRACTS, doctor
  js → @axiomasoft/chatom               headless TS client (REST + realtime + store) · ./vue · ./react
                                  · ./widget (web component) — один npm-пакет, подпути

axiomasoft/chatom-attachments     plugin: attachment node + upload lifecycle + storage drivers
  js → @axiomasoft/chatom-attachments        · ./vue · ./react
axiomasoft/chatom-voice-message   plugin: voice-message node, audio probe; requires attachments SPI
  js → @axiomasoft/chatom-voice-message      · ./vue · ./react
axiomasoft/chatom-poll            plugin: interactive poll node + votes
  js → @axiomasoft/chatom-poll               · ./vue · ./react
axiomasoft/chatom-forum           plugin: forum channel type, topics, votes, moderation…
  js → @axiomasoft/chatom-forum              · ./vue
axiomasoft/chatom-webhooks        endpoints, Standard Webhooks signing, SSRF-safe egress, deliveries
axiomasoft/chatom-broadcasting    Laravel broadcasting / Reverb / Redis adapters for realtime contract
axiomasoft/chatom-presence        presence + typing stores (cache/redis)
axiomasoft/chatom-search          search driver(s) + search endpoint
axiomasoft/chatom-testkit         (require-dev) plugin contract tests, fakes, space fixtures
axiomasoft/chatom-full            metapackage (набор по умолчанию, lockstep self.version)
```

Правило рёбер: `companion → core (#[Api]|#[Spi])`; `voice-message → attachments (#[Spi] only)`;
`companion ↛ internals другого пакета`; `core ↛ любой companion`. Push: пакет удаляется из 1.0
(16 строк, без драйвера) — контракт `PushDriver` остаётся в core; вернуть пакет, когда будет FCM/APNs
(D20).

Почему outbox в core, а не отдельным пакетом (расхождение с аудитом A-15): событие должно
фиксироваться в той же транзакции, что и доменная запись (receipts уже ссылаются на
`delivery_intent_id`); outbox — механизм надёжности самого core, а не функция доставки.
Webhooks/broadcasting — потребители outbox через relay-контракт.

## 3. Раскладка пакета (PHP + JS колоцированы)

```text
packages/voice-message/
├── composer.json                 # axiomasoft/chatom-voice-message, PSR-4 Chatom\VoiceMessage\ → src/
├── package.json                  # @axiomasoft/chatom-voice-message (private:false), exports ".", "./vue", "./react"
├── .gitattributes                # export-ignore: /js /package.json /tsconfig*.json /vite.config.ts /tests/js
├── README.md  CHANGELOG.md(генерируемый срез)  LICENSE
├── config/chatom-voice-message.php
├── database/schema/              # неизменяемые schema steps (см. §7)
├── resources/lang/ …
├── src/                          # PHP: Chatom\VoiceMessage\{Plugin, Payload, Probe, Http, Internal\…}
├── js/
│   ├── core/index.ts             # headless: типы payload, codec, регистрация узла (framework-free)
│   ├── vue/index.ts  VoiceMessageRenderer.vue
│   └── react/index.tsx
├── tests/
│   ├── Unit/ Feature/ Arch/      # Pest + Testbench, bootstrap только core + attachments + этот пакет
│   └── js/                       # Vitest
└── testbench.yaml
```

Корень монорепо: `pnpm-workspace.yaml` (`packages/*`, `apps/*`), один `pnpm-lock.yaml`,
`apps/playground` (бывш. `clients/playground`), `apps/docs` (VitePress, бывш. `docs/`?— решение PLAN3.P13),
корневой `tests/Integration` — только кросс-пакетные комбинации и consumer-сценарии.
Каталог `clients/` упразднён.

JS-правила: ESM-only; `exports` с `types` первым; vue/react — `peerDependencies` +
`peerDependenciesMeta.optional`; `@axiomasoft/chatom` — peer с диапазоном `^<major>.<minor>`
(никогда `"*"`); сборка Vite library mode / tsup [выбор в P02]; проверки `publint`,
`attw --pack`, `npm pack --dry-run`; renderer регистрируется через registry `@axiomasoft/chatom/vue`
(`registerNodeRenderer('chatom.voice-message', Component)`, дубликат → ошибка).
Версии: lockstep для всех Composer+npm пакетов одной серии (как Filament/Laravel framework).

## 4. Namespaces и классификация API

- Core: `Chatom\` + закрытый список первых сегментов-модулей. Companion `X` владеет `Chatom\X\`.
  Зарезервированные сегменты companions запрещены в core (scanner).
- Внутри пакета — **feature modules** (D21), напр. core:
  `Chatom\Channels`, `Chatom\Members`, `Chatom\Messages`, `Chatom\Reactions`, `Chatom\Pins`,
  `Chatom\Mentions`, `Chatom\ReadState`, `Chatom\Documents` (message document + extension nodes),
  `Chatom\Spaces`, `Chatom\Operations` (receipts/idempotency), `Chatom\Outbox`,
  `Chatom\Realtime`, `Chatom\Authorization`, `Chatom\Diagnostics`, `Chatom\Plugins` (SPI registrar),
  `Chatom\Schema`, `Chatom\Http`, `Chatom\Support` (только domain-free утилиты).
- В каждом модуле: публичные `Contracts/`, `Data/`, `Enums/`, `Events/`, `Exceptions/` на верхнем
  уровне модуля; реализация — `Chatom\<Module>\Internal\…` (модели, репозитории, сервисы,
  контроллеры, jobs). Roave-baseline исключает `#\\Internal\\#`.
- Атрибуты `Chatom\Attributes\Api`, `Chatom\Attributes\Spi` (+ `since: '1.0'`); scanner строит
  манифест `api-manifest.json` и сравнивает со snapshot; тип без атрибута вне `Internal` → ошибка
  («каждый не-internal тип обязан быть классифицирован»).

## 5. Application API (для приложения)

- Фасад `Chatom` → методы, возвращающие **интерфейсы** модулей:
  `Chatom::messages(): Messages` (`send(SendMessage): SendMessageResult`, `edit`, `delete`, …),
  `channels(): Channels`, `members(): Members`, `reactions()`, `pins()`, `readState()`,
  `spaces(): Spaces`.
- Команды — immutable `final readonly` DTO с именованными аргументами и валидацией в конструкторе
  (`SendMessage::text(channel: …, sender: …, body: …)` фабрики).
- Результаты — immutable `*Result`/`*View` DTO (D24: Eloquent-модели не
  проходят через Application API; для «Laravel-way» доступа есть `#[Spi]` model-override —
  см. §6). Каждый result несёт `ReceiptCode` (created/replayed/…).
- Ошибки — иерархия `ChatomException` с машинным `ErrorCode` enum (стабильные коды = wire `error`).

## 6. Extension SPI (для пакетов/плагинов)

```php
#[Spi] interface Plugin {
    public function manifest(): PluginManifest;         // id, version, requires core SPI ^1.0, requires plugins
    public function register(PluginRegistrar $r): void; // только декларации, без I/O
}
```
Registrar (всё — FQCN/скаляры → config-cache/optimize-safe, компилируется в `CompiledPluginGraph`):
`messageNode(NodeDefinition)`, `channelType(ChannelTypeDefinition)`, `schema(SchemaComponent)`,
`stage(Pipeline, StageDefinition)`, `eventFamily(EventFamilyDefinition)`, `routes(RouteContributor)`,
`policy(Ability, PolicyClass)`, `healthCheck(HealthCheck)`, `capability(Capability)`,
`config(ConfigSection)`, `repairRebuilder(ProjectionRebuilder)`, `command(CommandClass)`.
Регистрация плагина: companion ServiceProvider делает `Plugins::add(VoiceMessagePlugin::class)`
в `register()` (FQCN в список, без мутации чужого config). Компилятор падает на: дубль slug/id,
несовместимая версия SPI, цикл зависимостей, отсутствующий якорь стадии, попытка заменить
mandatory stage, interactive-узел без handler, child-state без schema component, коллизия
таблиц, неподдерживаемая id strategy, отсутствующий required plugin.
Model/policy override (D24): `#[Spi]` абстрактные базовые модели + `Space::models([...])`
остаются, но контракт — только документированные колонки и отношения.

## 7. Схема

- `SchemaComponent` (core, каждый плагин) = упорядоченный список неизменяемых `SchemaStep`
  классов (`V1_CreateMessages`, `V2_AddEditedBy` …), каждый `up(SpaceSchema $s)`/`down()`
  получает space (connection, prefix/table map, id strategy) — никакого чтения текущего config.
- Исполнение: D25. Рекомендация: **Laravel `migrations` = единственный журнал**; для каждой
  (space × component × step) существует одна миграция с детерминированным именем
  `chatom_<space>_<component>_<step>`; default-space миграции грузятся из пакета
  (`loadMigrationsFrom`), для остальных space `chatom:schema:sync` генерирует тонкие файлы,
  вызывающие **конкретный** шаг (`SchemaSteps::apply('poll', 'V1_CreatePolls', 'support')`);
  `chatom:schema:status|doctor` сверяет ожидаемое (граф плагинов × spaces) с журналом и
  фактической схемой (колонки/индексы/FK по имени). Добавление плагина к существующим space:
  `composer require` → `chatom:schema:sync` → `migrate`.
- Перед 1.0 — **сквош**: все текущие миграции core/poll/forum/attachments/webhooks → baseline
  `V1_*` шаги (нет установок → можно). bigint для position/counters, без дубля индекса,
  все индексы/FK/unique явно именованы (≤63 символов, hash-suffix), string вместо DB enum,
  единое имя дискриминатора.
- Коллизии `(connection, schema, table)` — ошибка компиляции (кроме явного shared storage policy).
- Partial failure: каждый шаг атомарен (один объект DDL на шаг или транзакция на PG);
  повторный запуск после сбоя детектирует «шаг не записан, но объект есть» и требует
  `chatom:schema:repair --step=…` (никакого авто-destructive repair).

## 8. Operation pipeline

- Для каждой команды (send, edit, delete, react, unreact, pin, unpin, extension-action,
  channel create/update/archive, membership) — `OperationPipeline` из именованных стадий.
- Фазы: `prepare` (вне транзакции: normalize, parse) → `authorize` → `validate` →
  `[tx] lock → authorize(recheck) → persist → project → record-outbox [/tx]` →
  `after-commit` (broadcast, push, notify).
- Core-стадии фиксированы (mandatory, неудаляемы, непереставляемы). Плагины добавляют
  `StageDefinition::make('voice.probe')->in(Phase::Validate)->after('core.validate-content')`.
  Стадия декларирует `sideEffects: none|db|after-commit`; компилятор запрещает сетевые/
  after-commit эффекты внутри tx-фаз и отклонение (throw) после `persist` кроме rollback-семантики.
- Граф компилируется (topological sort, tie-break по stage id) при boot/optimize.
  Одна транзакционная обёртка (`SpaceTransaction`) для всех путей.
- Низкоуровневая замена core-стадий — только `#[Internal]` API с явным именем `unsafe…`.

## 9. Конфигурация

- Каждый пакет — свой файл/ключ: `config/chatom.php` (core), `chatom-webhooks.php`, … .
- Boot: `ConfigurationCompiler` (core) + `ConfigSection` плагинов → `RuntimeDefinitions`
  (immutable, typed: `MessageLimits`, `PaginationLimits`, `RouteSettings`, `WebhookPolicy`…),
  кэшируется `chatom:optimize`. Runtime читает только типизированные объекты из контейнера.
- Опасное — только явным флагом (`limits.unbounded = false`, `allow_unsafe_* = false`); в
  `production` небезопасная комбинация — исключение при boot.

## 10. Wire

- События: CloudEvents-совместимый JSON envelope (D26): `specversion:"1.0"`, `id`,
  `source:"chatom://<app>/<space>"`, `type:"chatom.message.created"`, `time`,
  `datacontenttype:"application/json"`, `dataschema:"https://…/chatom/events/message.created/1.json"`,
  `subject:"channel/<id>"`, `data`, расширения `chatomspace`, `chatomactor`, `chatomrevision`,
  `chatomposition`. Breaking payload → новый `type` суффикс `.v2` + новый `dataschema`.
- Webhooks: Standard Webhooks v1 (`webhook-id/-timestamp/-signature`), тело = envelope.
- REST: OpenAPI 3.1 contract-first (`resources/contracts/openapi.json` каждого пакета, core
  агрегирует), ошибки RFC 9457 problem+json с `code` из `ErrorCode` (D26).
- TS-типы wire генерируются из JSON Schema (один источник), не пишутся руками.
- AsyncAPI 3 документ для realtime/webhook каналов (генерируется).

## 11. Планка качества «идеальная кодовая база»

PHPStan level max (10) + `phpstan-strict-rules` + bleedingEdge на **всех** пакетах, пустой
baseline; type coverage 100% для `#[Api]/#[Spi]`, ≥99% общий; Rector (PHP 8.4 + Laravel sets)
чистый; Pint; все классы `final` кроме `#[Spi]` базовых; `readonly` DTO; именованные аргументы;
никаких комментариев-истории (только «почему»); mutation MSI: authz/security ≥95%,
operations/idempotency ≥90%, schema/compiler ≥90%, остальное ≥75%; ESLint/Biome + strict TS;
publint/attw; Roave BC (с RC); composer-dependency-analyser per package.

## 12. Акторы и агенты (D31)

- Актор — `ActorRef{type, id}`; `type` — стабильный alias зарегистрированного типа (`user`, `bot`,
  …), не FQCN. Разные типы живут в разных таблицах приложения; совпадение id разных типов
  допустимо. Схема: `<role>_type` + `<role>_id` во всех ссылках; wire: `ActorRef` в `data`,
  `chatomactor: "<type>:<id>"`; TS: `ActorRef`.
- `ActorProvider` per type (resolve/resolveMany/аутентификация) вместо `UserResolver`; вид
  актора `human|agent`; `origin` события вычисляет сервер.
- Agent SPI (`Chatom\Agents`, `#[Spi]`): `Agent`, реестр `AgentHandler`, `TriggerPolicy`,
  after-commit вызов через очередь, анти-цикл, ответ только через операцию send; обработчик
  асинхронный, допускает поэтапный ответ через revision. «Мозги» (LLM, botkit) — отдельные
  мосты вне core и вне 1.0.
