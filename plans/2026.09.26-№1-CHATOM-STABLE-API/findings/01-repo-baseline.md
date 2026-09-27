# F01 — Факты репозитория на старте PLAN2

RAG:— (всё ниже проверено по дереву `main` @ `18fdea8`, 2026-09-26). Исполнитель P00 обязан
перепроверить цифры на своём коммите и зафиксировать дрейф.

## Публикация и совместимость

| Факт | Значение | Как проверено |
|:--|:--|:--|
| Git-тег | `v0.5.0` (локально и на `origin`) | `git tag -l`, `git ls-remote --tags origin` |
| GitHub `axiomasoft/chatom` | API возвращает not-found без токена → приватный | `curl api.github.com/repos/axiomasoft/chatom` |
| Packagist vendors `axioma-studio`, `axiomasoft`, `chatom` | пусто (ни одного пакета) | `packagist.org/packages/list.json?vendor=…` |
| npm `@chatom/client` / org `chatom` | 404 / «Scope not found» | `registry.npmjs.org` |

**Вывод:** внешних потребителей нет → breaking changes сейчас бесплатны. Deprecation-алиасы,
`replace`/`abandoned` metadata и upgrade-путь с 0.5.0 **не нужны** (решение Q-COMPAT).
npm-scope `@chatom` не занят нами → риск: его может занять третья сторона (Q-VENDOR).

## Пакеты (Composer)

| Каталог | Composer name | PSR-4 | PHP файлов / строк |
|:--|:--|:--|--:|
| `packages/core` | `axioma-studio/chatom` | `Chatom\` → `src/` | 342 / 26 855 |
| `packages/delivery` | `axioma-studio/chatom-delivery` | **`Chatom\` → `src/`** | 27 / 3 117 |
| `packages/attachments` | `axioma-studio/chatom-attachments` | **`Chatom\` → `src/`** | 8 / 906 |
| `packages/presence` | `axioma-studio/chatom-presence` | **`Chatom\` → `src/`** | 5 / 442 |
| `packages/search` | `axioma-studio/chatom-search` | **`Chatom\` → `src/`** | 4 / 330 |
| `packages/push` | `axioma-studio/chatom-push` | `Chatom\Push\` | 1 / 16 (пустышка) |
| `packages/forum` | `chatom/forum` | `Chatom\Forum\` | 136 / 11 332 |
| `packages/poll` | `chatom/poll` | `Chatom\Poll\` | 9 / 1 205 |
| `packages/voice` | `chatom/voice` | `Chatom\Voice\` | 5 / 559 |
| `packages/full` | `axioma-studio/chatom-full` | metapackage | — |

- Четыре пакета пишут классы в общие namespace core: например `Chatom\Services\Webhooks\*`,
  `Chatom\Jobs\DeliverWebhook`, `Chatom\Models\Webhooks\*` (delivery),
  `Chatom\Models\Attachments\Attachment`, `Chatom\Http\Controllers\AttachmentController`
  (attachments), `Chatom\Http\Controllers\PresenceController` (presence),
  `Chatom\Services\Messages\SearchService` (search).
- Три vendor-префикса: `axioma-studio/*`, `chatom/*`; GitHub org — `axiomasoft`.
- `docs/architecture/structure.md` утверждает `Chatom\Delivery\` и `^0.1` — **расходится с кодом**.

## Связность core → companions (факты)

- Core владеет схемой delivery: `PanelTablesBuilder::createDeliveryLedger()` создаёт `outbox`,
  `webhook_endpoints`, `webhook_deliveries` (`packages/core/src/Schema/PanelTablesBuilder.php:462`),
  хотя docblock того же класса (строки 24–26) говорит обратное.
- Core владеет схемой attachments: `defineAttachments()`, `AttachmentLifecycleSchema`,
  `AttachmentStagingSchema`; core-классы `Models/Messages/Message.php`,
  `Http/Resources/AttachmentResource.php`, `Capabilities/CapabilityCompiler.php`,
  `Console/Commands/MakePanelCommand.php` ссылаются на `Chatom\Models\Attachments\Attachment`
  (класс физически в пакете attachments).
- Core config (`packages/core/config/chatom.php`, 440 строк) содержит секции `webhooks`,
  `attachments`, `presence`, `drivers` для чужих пакетов; `Support/Config.php` имеет
  `webhook*()`-геттеры, которые читает delivery.
- Companions (forum/poll/voice) импортируют ~60 разных core-типов: `Support\PanelTransaction` (17),
  `Contracts\Chatable` (16), `Panels\Panel` (15), `Models\Messages\Message` (15),
  `Panels\PanelRegistry` (13), `Models\Channels\Channel` (11), `Models\Concerns\HasChatomKey` (10),
  `Schema\IdStrategyResolver` (7), `Http\Controllers\Controller` (7),
  `Services\ChannelTypes\SenderAuthorization` (5) и т.д. Это фактический, неявный SPI.
- Регистрация companions — мутацией чужого config в `register()`:
  `chatom.extensions` (poll, voice), `chatom.channel_types`, `chatom.panels` (forum).

## Схема и миграции

- Миграции default-панели вызывают текущий `PanelTablesBuilder::createTable()` → историческая
  миграция `…000003_create_chatom_messages_table.php` уже создаёт колонки, которые «добавляет»
  `…000015_add_message_position_and_revision.php` (там `if (! Schema::hasColumn…)`-guards).
  Это прямое подтверждение проблемы «исторические миграции зависят от mutable builder».
- Все миграции default-панели и poll хардкодят `(new Panel)->id('default')` — игнорируют
  настроенную default-панель (connection/prefix); poll-таблица создаётся только для default.
- `createAll()` не идемпотентен для base-таблиц (нет `hasTable`), идемпотентен для delivery.
- `messages`: одновременно `index(['channel_id','position'])` и `unique(['channel_id','position'])`.
- Позиции/счётчики — `unsignedInteger` (32 bit): `next_message_position`, `position`,
  `reply_count`, `member_count`, `unread_count`, `last_read_position`, `revision`.
- Дискриминатор: колонка `panel` в channels/messages/outbox/extension-таблицах; `panel_id` в
  receipts; в members/reactions/pins/mentions дискриминатора нет.
- `receipts` использует DB `enum` (`state`, `outcome`, `retention`) — дорогая эволюция.
- `attachments.channel_id/actor_*` — `string`, а `message_id` — strategy-aware reference.
- `docs/reference/data-model.md` утверждает «все индексы явно именованы» и «поддержка PostgreSQL,
  MySQL, SQLite одинаково» — в builder большинство индексов с автоименем, MySQL-джобы в CI нет.

## Pipeline

- `SendMessagePipeline::MANDATORY_STAGES = [ValidateContent, AuthorizeSender, PersistMessage]`,
  проверка порядка — **на каждый send в runtime**, не при boot/compile.
- Список пайпов = `panel override ?? config('chatom.pipeline.send_message')` + channel-type
  `extraPipes` + panel `extraPipes` — extra-пайпы всегда ПОСЛЕ `PersistMessage` без ограничений.
- `TriggerWebhooks` (запись outbox) — обычный удаляемый pipe.
- Путь без `clientMessageId` открывает транзакцию через `DB::connection()->transaction`, путь с
  ключом — через `PanelTransaction::run` (две разные транзакционные обёртки).
- Pipeline есть только у send; edit/delete/react/pin/extension-action — сервисные методы без
  расширяемых стадий.

## Качество/инструменты

| Инструмент | Состояние |
|:--|:--|
| PHPStan | level 6, paths: только core/poll/forum/voice (delivery/attachments/presence/search/push НЕ анализируются) |
| Pint, Rector | есть (`lint:check`, `refactor:check`) |
| Pest | ^4, 253 test-файла, все в корневом `tests/` (нет per-package test suites) |
| Type coverage | `--min=98` |
| Infection | `tools/quality/infection.json5`, 4 каталога core, `minMsi: 0` |
| API snapshot | `tests/Arch/__snapshots__/api-surface.snapshot.php` (1173 строк) + `client-surface.snapshot.txt` |
| Arch gates | `tests/Arch/*`, `ArchitectureGateScanner`, ADR-0004 allowlists |
| `@api`/`@internal` | 5 / 0 файлов |
| Классы | 537 типов, 436 `final`, 22 не-final (модели, policies, Reactions pilot) |
| Static mutable state | `Events/EventFamilyRegistry` (`private static ?array $byWire/$byFamily`) |
| Raw `config(` в core вне Config/Configuration | 24 вызова |
| CI matrix | PHP 8.3/8.4 × Laravel 11/12/13 на SQLite; PostgreSQL 16 в отдельных джобах; нет MySQL, нет PHP 8.5 |
| Контракты | `packages/core/resources/contracts/openapi.json` (OpenAPI 3.1.1, 22 paths), `events/*.json` (22 схемы + envelope) |
| Code comments | много ссылок на историю плана («Slice 4, Part A3», «TODO(slice-6)», «D19», «P07 may rename headers») |
| Структура | смешанная: слойная (`Models/`, `Services/`…) + feature-first pilot `Reactions/` с bridge-классами (ADR-0003) |

## JS-клиенты (`clients/`)

npm workspaces: `client` (headless TS SDK), `vue` (UI kit, 40 файлов), `react` (25), `forum`
(`.`, `./vue`), `poll`, `voice` (по одному `*Renderer.vue`), `widget` (Web Component),
`playground`. Все `0.5.0`, strict TS (`strict`, `noUncheckedIndexedAccess`,
`exactOptionalPropertyTypes`). Peer-диапазоны `@chatom/*: "*"`. Нет линтера, нет publint/attw.

## Webhook-подпись и события

- Подпись: собственный формат `v1=<hex hmac>` над `chatom-webhook-v1\n keyVersion\n ts\n
  deliveryId\n eventId\n destinationRevision\n body` (`packages/delivery/src/Services/Webhooks/WebhookSignature.php`).
  Секреты — `encrypted` cast (APP_KEY; ротация ключа через `APP_PREVIOUS_KEYS` поддерживается Laravel).
- Envelope событий: собственный `{event, event_id, version, occurred_at, panel, actor_id, origin, data}`
  (`packages/core/src/Events/EventEnvelope.php`).
