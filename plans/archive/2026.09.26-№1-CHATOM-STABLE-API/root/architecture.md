# Chatom 1.0 — нормативная архитектура

Этот документ задаёт целевую архитектуру Chatom 1.0. Публичные контракты, wire-форматы,
схема данных, зависимости пакетов и экспортируемые client API являются SemVer-поверхностями;
до первого релиза они меняются без compatibility aliases, после него — только по SemVer (D16, D28).

## 1. Инварианты

1. Core не импортирует companions и не знает их таблиц, config-ключей или реализаций. Companion
   зависит только от объявленных `#[Api]` и `#[Spi]` core; единственное межпакетное SPI-ребро
   companions — `voice-message → attachments` (D20).
2. Каждый FQCN, config-ключ, таблица, publish-tag, artisan-префикс, npm export и wire `type`
   имеет ровно один пакет-владелец. Пакет не пишет в таблицы другого пакета (D20, D22).
3. Пакет содержит собственные Composer/npm manifests, код, schema steps, config, assets, тесты
   и документацию; companions устанавливаются и тестируются независимо от других companions (D20, D27).
4. Публичным является только тип, помеченный `#[Api]` или `#[Spi]`. Остальные реализации
   находятся в `Internal`; wire-контракты объявляются JSON Schema/OpenAPI отдельно (D21, D24, D26).
5. Авторизация, транзакция, outbox-запись и обязательные стадии pipeline не отключаются config.
   Runtime использует скомпилированные immutable definitions (D21, D25).
6. Выпущенный schema step неизменяем; новая форма схемы получает новый step. Пакет меняет
   только принадлежащие ему таблицы (D20, D25).
7. Канонические имена и запрещённые синонимы задаёт `root/glossary.md`; механические замены
   задаёт `artifacts/P00/rename-map-glossary.csv` (D23, D35).

## 2. Пакеты и зависимости

Core — `axiomasoft/chatom` (`packages/core`) и npm `@axiomasoft/chatom`. Runtime companions:
`attachments`, `voice-message`, `poll`, `forum`, `webhooks`, `broadcasting`, `presence`, `search`.
`testkit` является dev-пакетом, `full` — lockstep metapackage. Пакеты `delivery` и `push`
отсутствуют; generic outbox находится в core, webhook и broadcast delivery разделены (D20, D28, D29).
В core остаются realtime, push, search и storage contracts с infrastructure-free null drivers;
`PushDriver` не удаляется вместе с пакетом `push`. `axiomasoft/chatom-full` включает
ровно core, attachments, webhooks, broadcasting и presence (D20).

```mermaid
graph LR
  attachments --> core
  voice_message[voice-message] --> core
  voice_message --> attachments
  poll --> core
  forum --> core
  webhooks --> core
  broadcasting --> core
  presence --> core
  search --> core
```

Все runtime-рёбра companions направлены к core. `voice-message` дополнительно использует только
attachment SPI. Companion не импортирует `Internal` другого пакета (D20, D22).

## 3. Таблица владельцев

Таблица является единым источником для ownership gate P01.3. Более специфичный pattern имеет
приоритет над `Chatom\\` core; зарезервированные companion roots запрещены в core (D20, D22).

| surface | pattern | owner_package |
|:--|:--|:--|
| fqcn-root | `Chatom\\` кроме зарезервированных roots | core |
| fqcn-root | `Chatom\\Attachments\\` | attachments |
| fqcn-root | `Chatom\\VoiceMessage\\` | voice-message |
| fqcn-root | `Chatom\\Poll\\` | poll |
| fqcn-root | `Chatom\\Forum\\` | forum |
| fqcn-root | `Chatom\\Webhooks\\` | webhooks |
| fqcn-root | `Chatom\\Broadcasting\\` | broadcasting |
| fqcn-root | `Chatom\\Presence\\` | presence |
| fqcn-root | `Chatom\\Search\\` | search |
| config-key | `chatom` / `chatom.*` | core |
| config-key | `chatom-attachments` / `chatom-attachments.*` | attachments |
| config-key | `chatom-voice-message` / `chatom-voice-message.*` | voice-message |
| config-key | `chatom-poll` / `chatom-poll.*` | poll |
| config-key | `chatom-forum` / `chatom-forum.*` | forum |
| config-key | `chatom-webhooks` / `chatom-webhooks.*` | webhooks |
| config-key | `chatom-broadcasting` / `chatom-broadcasting.*` | broadcasting |
| config-key | `chatom-presence` / `chatom-presence.*` | presence |
| config-key | `chatom-search` / `chatom-search.*` | search |
| table-prefix | `chatom_channels`, `chatom_members`, `chatom_messages`, `chatom_reactions`, `chatom_mentions`, `chatom_pins`, `chatom_idempotency_*`, `chatom_outbox` | core |
| table-prefix | `chatom_attachments*` | attachments |
| table-prefix | `chatom_voice_message*` | voice-message |
| table-prefix | `chatom_polls*` | poll |
| table-prefix | `chatom_forum_*` | forum |
| table-prefix | `chatom_webhook_*` | webhooks |
| publish-tag | `chatom-config`, `chatom-schema`, `chatom-contracts` | core |
| publish-tag | `chatom-<companion>-config`, `chatom-<companion>-schema`, `chatom-<companion>-contracts` | named companion |
| artisan-prefix | `chatom:*` кроме зарезервированных companion groups | core |
| artisan-prefix | `chatom:<companion>:*` | named companion |
| npm | `@axiomasoft/chatom` and `./vue`, `./react`, `./widget` | core |
| npm | `@axiomasoft/chatom-<companion>` and implemented framework subpaths | named companion |
| wire-type | `chatom.message.*`, `chatom.channel.*`, `chatom.member.*`, `chatom.space.*` | core |
| wire-type | `chatom.<companion>.*` | named companion |

Composer names follow `axiomasoft/chatom[-<package>]`; npm names follow
`@axiomasoft/chatom[-<package>]`. Versions are lockstep and split repositories are published
from the monorepo source (D17, D28).

## 4. Package layout and clients

Each package uses `src/`, optional `js/{core,vue,react}`, `config/`, `database/schema/`,
`resources/`, `tests/`, `README.md`, `composer.json` and optional `package.json`. The root uses
`pnpm-workspace.yaml`, one lockfile, `apps/playground`, and integration-only root tests (D27).

Client packages are ESM-only. `exports` lists `types` first; Vue and React are optional peers;
package builds run `publint`, `attw --pack`, typecheck, tests, and `npm pack --dry-run`.
Core exports headless, `./vue`, `./react`, and `./widget`; a companion exports only implemented
framework adapters. Core ships both Vue and React surfaces (D27, D30).

## 5. Namespaces and modules

Core owns exactly these 31 first namespace segments:

`Actors`, `Agents`, `Audit`, `Authorization`, `Capabilities`, `Channels`, `Configuration`,
`Diagnostics`, `Documents`, `Errors`, `Events`, `Facades`, `Http`, `Internal`, `Members`,
`Mentions`, `Messages`, `Notifications`, `Operations`, `Outbox`, `Pins`, `Plugins`, `Reactions`,
`ReadState`, `Realtime`, `Repair`, `Schema`, `Spaces`, `Storage`, `Support`, `Telemetry`.

`ChatomServiceProvider`, `Chatom`, and `ChatManager` are the only root types. `Facades` and
`Internal` are infrastructure segments. Within a domain module, declared `Contracts`, `Data`,
`Enums`, `Events`, and `Exceptions` remain public-level segments; implementation belongs below
`Internal`. Old layer roots such as `Models`, `Services`, `Repositories`, `Policies`, `Pipeline`,
`Content`, and `Panels` do not remain at the root (D21, D22, D36).

Companion `X` owns `Chatom\\X\\`. The complete type-by-type destination is
`artifacts/P00/move-map-packages.csv`; P02 owns package moves and P03 owns final namespace and
`Internal` placement (D20, D21, D22, D36).

## 6. Application API and Extension SPI

The `Chatom` facade returns module interfaces such as `Messages`, `Channels`, `Members`,
`Reactions`, `Pins`, `ReadState`, and `Spaces`. Commands are immutable readonly DTOs; results are
immutable `*Result` or `*View` DTOs. Application API does not expose Eloquent models (D24).

Extension SPI consists of attributed contracts and declarative registrations compiled into an
immutable plugin graph: message nodes, channel types, schema components, pipeline stages, event
families, routes, policies, health checks, capabilities, config sections, repair rebuilders and
commands. Duplicate identifiers, graph cycles, missing anchors or plugins, table collisions and
invalid id strategies fail during compilation (D21, D24).

Abstract model and policy override points may be `#[Spi]`; consumers may rely only on documented
columns and relations. Concrete implementation types remain internal (D24).

## 7. Schema ownership

Each package publishes ordered immutable `SchemaComponent`/`SchemaStep` definitions. Laravel's
migration journal records each `(space, component, step)` once; default-space migrations load from
the owning package and other spaces receive deterministic thin migrations. `chatom:schema:status`
and `chatom:doctor` compare the compiled expectation with journal and physical schema (D25).

Every index, foreign key and unique constraint has an explicit bounded name. A partial step is
reported and repaired only through an explicit named repair command. `PanelTablesBuilder` is
removed; schema components and steps carry its valid responsibilities (D23, D25, D35).

## 8. Operation pipeline

Operations use compiled named stages: prepare, authorize, validate, transactional lock,
authorize-recheck, persist, project, record-outbox, and after-commit. Mandatory core stages cannot
be removed or reordered. Plugin stages declare anchors and side effects; network work is forbidden
inside transaction phases. One `SpaceTransaction` wraps every mutation path (D21, D25).

Outbox rows are committed in the same transaction as domain state. Webhooks and broadcasting
consume the relay contract after commit; delivery implementations remain outside core (D20).

## 9. Configuration

Core uses `config/chatom.php`; every companion owns `config/chatom-<package>.php`. Boot compiles
core and plugin config sections into immutable typed runtime definitions. Runtime code does not
read mutable config or write another package's config namespace (D20, D21, D27).

## 10. Wire contracts

Events use CloudEvents 1.0 structured JSON with `chatom*` extensions and versioned schemas.
Webhooks use Standard Webhooks v1 headers and the event envelope. REST is OpenAPI 3.1; errors use
RFC 9457 `application/problem+json` with stable `ErrorCode`. TypeScript wire types are generated
from JSON Schema; AsyncAPI describes realtime and webhook channels (D26).

Wire `type`, field, config and source identifiers follow glossary v1. A breaking payload receives
a new type/schema version; the glossary rename map changes names without silently changing payload
shape (D23, D26, D35).

## 11. Actors and agents

Every actor reference is `ActorRef{type,id}`. Persistent roles use `<role>_type` plus `<role>_id`;
wire uses `{type,id}` and CloudEvents carries `chatomactor`. `ActorProvider` resolves each stable
actor type; `ActorKind` is `human|agent`, and the server computes event origin (D31, D35).

The Agent SPI contains `Agent`, `AgentHandler`, and `TriggerPolicy`. Invocation happens after
commit through a queue, enforces loop prevention, and sends responses through normal message
operations. LLM and bot-framework bridges stay outside core (D31).

## 12. Quality and supported platform

The supported platform is PHP `^8.4`, Laravel `^12|^13`, Pest 5, PostgreSQL 17/18, MySQL 8.4/9.7,
and SQLite for development. CI proves the declared runtime and database matrix (D18, D19).

All packages run Pint, Rector, PHPStan max with strict rules and no baseline, architecture gates,
package tests, integration/golden tests and relevant JS checks. Public API/SPI has full type
coverage; mutation thresholds protect authorization, idempotency, schema/compiler and remaining
code according to risk. Execution and independent-review routes follow the committed execution
sheet (D18, D34).

Forum is the 1.0 SPI proof package. Core React remains supported; forum does not add React before
1.0 (D29, D30).

## 13. Evidence and execution boundary

P00 measurements are reproducible plan evidence bound to the measured commit and environment;
a repaired measurement command records its exact deviation rather than changing product scope
(D33). Registry ownership actions remain external owner-only release prerequisites (D17).

P00.4 did not change phase composition or order: D35 supplies rename data already owned by P03,
and D36 accepts the module map already owned by P03/P04. No phase index replan is required
(D35, D36).

## 14. Карта решений

| Decision | Домашняя секция |
|:--|:--|
| D16 | §1 Инварианты |
| D17 | §3 Таблица владельцев |
| D18 | §12 Качество и платформа |
| D19 | §12 Качество и платформа |
| D20 | §2 Пакеты и зависимости |
| D21 | §5 Namespaces и modules |
| D22 | §3 Таблица владельцев |
| D23 | §1 Инварианты |
| D24 | §6 Application API и Extension SPI |
| D25 | §7 Schema ownership |
| D26 | §10 Wire contracts |
| D27 | §4 Package layout и clients |
| D28 | §2 Пакеты и зависимости |
| D29 | §12 Качество и платформа |
| D30 | §4 Package layout и clients |
| D31 | §11 Actors и agents |
| D33 | §13 Evidence и execution boundary |
| D34 | §12 Качество и платформа |
| D35 | §10 Wire contracts |
| D36 | §5 Namespaces и modules |
