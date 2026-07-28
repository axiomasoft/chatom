# P8.1 — Карта документации против замороженной поверхности

Артефакт производит **P8.1**. Приёмная сторона переноса доков (D43) — приёмный реестр `DOC-*`
и реестр покрытия `COV-*` суть ДВОЙНОЙ гейт закрытия item'а. Числа — на `45e14d5`, если не
указано иное; команды пересчёта — в тексте рядом с числом.

## 1. Карта типов Diátaxis

Diátaxis различает РОВНО четыре формы документации (`RAG:✅ 2026-07-26 —
findings/P8-rag-release-docs-2026-07-26.md F1; https://diataxis.fr/ ·
https://diataxis.fr/tutorials-how-to/`). Различие `tutorial` ↔ `how-to guide` объявлено
НЕСВОДИМЫМ (study vs work), формулировка из трёх типов («объяснение / справочник /
инструкция»), унаследованная скелетом фазы и `P7.4`, — неполный пересказ (D40); она здесь
НЕ воспроизводится.

| Тип Diátaxis | Что отвечает | Раздел(ы) сайта | Правило приёмки |
|---|---|---|---|
| `tutorial` | Ведёт новичка учебным путём «от нуля до первого успеха»; пользователь **учится** | `guide/quick-start.md` | Единственный вход обучения; шаги воспроизводимы буквально, без развилок |
| `how-to guide` | Практическая инструкция уже компетентному пользователю для КОНКРЕТНОЙ задачи; пользователь **работает** | `guide/installation.md`, `advanced/extending.md`, `guide/testing.md` (новая), пост-`split`-остатки `features/*`, `realtime/*` | Задача названа в заголовке; шаги воспроизводимы; ссылается на `reference/*` за точными сигнатурами, не дублирует их |
| `reference` | Нейтральное техническое зеркало замороженной поверхности — факты, а не мнения | `guide/configuration.md`, `reference/rest-api.md`, `reference/events-and-commands.md`, `reference/drivers.md` | Один класс поверхности документируется РОВНО одной страницей-владельцем; дублирование в `how-to`/`features` иллюстративно, не канонично |
| `explanation` | Контекст, философия, «почему так», архитектурные развилки | `guide/introduction.md`, `concepts/*`, `features/per-viewer-projection.md`, новые `advanced/roadmap.md` / `advanced/ui-sdk-architecture.md` / `advanced/voice-design-notes.md` / `advanced/cross-platform-rendering.md` | Не несёт шагов «сделай X»; не несёт таблиц точных сигнатур (те — `reference`) |

**Правило «одна страница — один тип»:** страница, смешивающая типы, **разделяется** (вердикт
`split` в разделе 2), а не помечается «комбинированной».

## 2. Реестр страниц `PG-*`

Покрывает все **42** файла (`git ls-files 'docs/*.md' 'docs/*/*.md' 'docs/ru/*.md'
'docs/ru/*/*.md' | wc -l` → `42` на `45e14d5`: `21` EN + `21` RU, множества путей идентичны —
`findings/P8-rag-release-docs-2026-07-26.md` F6). Один ряд = один контентный узел (EN+RU —
переводы одного текста), поэтому строк — `21`, файлов под ними — `42`.

Обоснование «уже написано» запрещено (D2); каждое основание ссылается на артефакт-источник.

| ID | Путь (EN) | Путь (RU) | Тип | Вердикт | Основание | Срез |
|---|---|---|---|---|---|---|
| PG-01 | docs/index.md | docs/ru/index.md | explanation | keep | Навигационная точка входа (`layout: home`) с кратким объяснением ценностного предложения (панели/драйверы/realtime/webhooks/headless identity/REST); не несёт шагов (не `how-to`), не несёт сигнатур (не `reference`), не ведёт обучающий путь пошагово (не `tutorial`) — ближайший тип по функции `explanation`. Основание: `root/philosophy.md` (P1.1) | — |
| PG-02 | docs/guide/introduction.md | docs/ru/guide/introduction.md | explanation | keep | «What chatom is/is not», «Open-core position», «The panels idea», «The ecosystem» — прямое зеркало философии ядра. Основание: `root/philosophy.md` (P1.1), `root/core-boundary.md` (P1.4, вариант C D11) | — |
| PG-03 | docs/guide/quick-start.md | docs/ru/guide/quick-start.md | tutorial | keep | Единственный на сайте учебный путь «Chatable-модель → канал → участник → сообщение → история → реакция/пин» — ровно тип `tutorial` (различие study/work, D40, F1) | — |
| PG-04 | docs/guide/installation.md | docs/ru/guide/installation.md | how-to | keep | Пошаговая практическая инструкция «require → install → Chatable → user resolver → publish» для уже принявшего решение установить пакет читателя | — |
| PG-05 | docs/guide/configuration.md | docs/ru/guide/configuration.md | reference | rewrite | Зеркалит `root/contracts/config-schema.md` (P2.4, `SEM-08`); раздел `idempotency.{store,ttl}` (`CFG-20`) ОТСУТСТВУЕТ (`grep -c 'idempotency' docs/guide/configuration.md` → `0` на `45e14d5`), при этом `D90` прямо адресует «требование идемпотентности … документации P8.1» — добавляется раздел по образцу соседних (`presence`, `attachments`) | — (вне `SLICE-*` P7.2; исполнение — отдельный план работ по докам, раздел 6) |
| PG-06 | docs/concepts/panels.md | docs/ru/concepts/panels.md | explanation | keep | «Why panels are the differentiator», «Anatomy of a panel» — концепция расширения-изоляции. Основание: `root/core-boundary.md` (P1.4), `EXT-02` | — |
| PG-07 | docs/concepts/channels-and-messages.md | docs/ru/concepts/channels-and-messages.md | explanation | keep | Концепция двух базовых сущностей и their пайплайна. Основание: `root/data-model.md` (P4.1, `TBL-01…03`), `MOD-01/03` | — |
| PG-08 | docs/concepts/members-and-grants.md | docs/ru/concepts/members-and-grants.md | explanation | keep | Концепция ролей, грантов и трёх пресетов типов канала. Основание: `ENUM-03` (`MemberRole`), `root/contracts/extension-points.md` (`EXT-11`) | — |
| PG-09 | docs/features/presence.md | docs/ru/features/presence.md | how-to | split | Смешивает `explanation` («Read receipts — a cursor, not a fan-out», «Typing … ephemeral by design») + `how-to` (REST-вызовы) + `reference`-дубликат (`SEM-09`/`SEM-06` уже зеркалятся `reference/rest-api.md`/`reference/events-and-commands.md`). `Split`: практический остаток → `how-to` «Use read receipts, typing & presence»; таблицы REST/Events — единственный канон в `reference/*`, здесь — иллюстрация со ссылкой | — (вне `SLICE-*`; отдельный план работ по докам) |
| PG-10 | docs/features/reactions-pins-mentions.md | docs/ru/features/reactions-pins-mentions.md | how-to | split | То же смешение: «The "event = state transition" rule» (`explanation`) + «Service usage»/REST (`how-to`) + REST/Events таблицы (`reference`, дубликат `SEM-09`/`SEM-06`) | — |
| PG-11 | docs/features/attachments-and-search.md | docs/ru/features/attachments-and-search.md | how-to | split | «Upload endpoint» + `AttachmentService::upload()` (`how-to`) вперемешку с REST-таблицами (`reference`, дубликат `SEM-09`) и объяснением swap-seam (`explanation`, `EXT-08`) | — |
| PG-12 | docs/features/forum.md | docs/ru/features/forum.md | how-to | split | Установка пакета + голосование/модерация (`how-to`) вперемешку с REST-таблицами `RTE-F-*` (`reference`, дубликат) и объяснением Wilson score/ранжирования (`explanation`) | — |
| PG-13 | docs/features/poll.md | docs/ru/features/poll.md | how-to | split | Установка + голосование (`how-to`) вперемешку с REST/схемой (`reference`, `TBL-P-*`/`SEM-09`) и «Per-viewer projection» (`explanation`, дубликат `features/per-viewer-projection.md`) | — |
| PG-14 | docs/features/voice.md | docs/ru/features/voice.md | how-to | split | Установка/конфигурация/биндинг своего probe (`how-to`) вперемешку с объяснением server-authoritative дизайна (`explanation`) — после `split` explanation-остаток принимает `LEG-08` (см. `DOC-04`, отдельная страница `advanced/voice-design-notes.md`, а не эта) | — |
| PG-15 | docs/features/per-viewer-projection.md | docs/ru/features/per-viewer-projection.md | explanation | rewrite | Чисто концептуальная страница (two-layer model, contract, `viewer_state`) — не смешивает типы, `split` не требуется. Основание: `root/contracts/extension-points.md` (`EXT-14`). Добавляется раздел «Design rationale», принимающий `LEG-07` (`planning/research/projection.md`, Part A принята `P0.2`/`P4`, Part B — `P5.5`; см. `DOC-03`) | SLICE-21 (приём `LEG-07`) |
| PG-16 | docs/realtime/broadcasting.md | docs/ru/realtime/broadcasting.md | how-to | split | «How it works» (`explanation`) + «Wiring Reverb/Echo»/«Testing» (`how-to`) + «Broadcast event names & payloads»/«Example payloads» (`reference`, дубликат `SEM-06`/`SEM-07` с `reference/events-and-commands.md`). `Split`: reference-часть консолидируется в `reference/events-and-commands.md` (единственный канон event-payload'ов), `how-to`-остаток — «Wire realtime broadcasting» | — |
| PG-17 | docs/realtime/webhooks.md | docs/ru/realtime/webhooks.md | how-to | split | «The transactional outbox»/«Delivery: at-least-once» (`explanation`) + «Signing & verification»/`chatom:relay` (`how-to`) + «Webhook event list» (`reference`, дубликат `SEM-07`). Explanation-остаток принимает **`WRK-131`** (граница обещания доставки, `root/data-model.md` `WIRE-REL-06`) как раздел «Delivery guarantee boundary» | — (приём `WRK-131`; вне `SLICE-*`) |
| PG-18 | docs/reference/rest-api.md | docs/ru/reference/rest-api.md | reference | rewrite | Канон REST (`SEM-09`, `SEM-10`, `SEM-11`, `SEM-18` — Error contract). Раздел `Extensions` (`RTE-20`, `POST messages/{message}/extensions/{instance}/actions`) ОТСУТСТВУЕТ (`grep -ni extension docs/reference/rest-api.md` даёт только forum-vote строку, не сам роут — на `45e14d5`) — добавляется. Тем же движением принимается **`WRK-130`** (докблок `ExtensionActionController` приведён к факту, `vendor/bin/pint --test` → `0`, `research/04-gap-list.md` `GAP-08`): новый раздел описывает уже исправленное поведение, страница не противоречит фиксу | — (приём `WRK-130`; вне `SLICE-*`) |
| PG-19 | docs/reference/events-and-commands.md | docs/ru/reference/events-and-commands.md | reference | rewrite | Канон событий (`SEM-05`/`SEM-06`) и команд (`SEM-15`). Команда `chatom:make-extension` (`CMD-02`) ОТСУТСТВУЕТ в разделе «Console commands» (перечислены только `install`/`make-panel`/`panel:migrations`/`relay`/`prune` + forum `rerank`, `6` из `7` core+forum команд) — добавляется. После `split` `PG-16`/`PG-17` эта страница принимает консолидированный реестр `event_registry`/envelope | — (вне `SLICE-*`) |
| PG-20 | docs/reference/drivers.md | docs/ru/reference/drivers.md | reference | keep | Канон драйверов (`SEM-01` частично: `CON-09/10/11/12/20`, `DRV-*`, `EXT-01`). Раздел «Config keys» дублирует `guide/configuration.md` §`drivers` иллюстративно (тот же паттерн, что принят для `reference/rest-api.md` цитат кода — не считается конфликтом владения) | — |
| PG-21 | docs/advanced/extending.md | docs/ru/advanced/extending.md | how-to | rewrite | Канон точек расширения (`SEM-17`, `EXT-01/05/06/07/13`). Два пробела: (а) шесть контрактов-репозиториев `EXT-12` (`CON-07/08/16/18/19/21` — `ChannelRepository`, `MessageRepository`, `ReactionRepository`, `AttachmentStoreRepository`, `PinRepository`, `MentionRepository`) не документированы НИ НА ОДНОЙ из 21 страницы (`grep -rli 'ChannelRepository\|MessageRepository\|PinRepository\|ReactionRepository\|AttachmentStoreRepository\|MentionRepository' docs/*.md docs/*/*.md` → пусто на `45e14d5`) — добавляется раздел «Custom repositories»; (б) контракт генерируемых `stubs` (`SEM-13`, `8` файлов) не описан — добавляется раздел «Generator stubs and their contract» | — (вне `SLICE-*`; отдельный план работ по докам) |

**Анти-подгонка чисел.** `21` строка `PG-*` при `42` файлах — тождество EN/RU-пары, а не
недосчёт; воспроизводится делением `42 / 2 = 21` и построчной сверкой (Validation п. 7).

## 3. Приёмный реестр `DOC-*`

Полон по ТРЁМ источникам (D53): **5** строк `LEG-*`/`migrate-to-docs` (P7.4), **6** строк
`WRK-*` с осью `доки` (P7.1: `WRK-127…132`), **1** строка `TST-*` с адресатом `P8.x` (P5.1:
`TST-51`). Из них **2** (`WRK-130`, `WRK-131`) приняты формой «через вердикт `PG-*`» (см.
раздел 2, легальная альтернатива по Implementation Rules item'а) и здесь строки НЕ дублируют —
остальные **9** несут собственную строку ниже.

| ID | Источник (LEG-*/WRK-*/TST-*) | Артефакт | Тип Diátaxis | Конечный путь EN | Конечный путь RU | Срез | Проверка |
|---|---|---|---|---|---|---|---|
| DOC-01 | LEG-01 | planning/next-roadmap.md | explanation | docs/advanced/roadmap.md | docs/ru/advanced/roadmap.md | SLICE-21 | `test -f docs/advanced/roadmap.md && test -f docs/ru/advanced/roadmap.md` |
| DOC-02 | LEG-06 | planning/ui-sdk-plan.md | explanation | docs/advanced/ui-sdk-architecture.md | docs/ru/advanced/ui-sdk-architecture.md | SLICE-21 | `test -f docs/advanced/ui-sdk-architecture.md && test -f docs/ru/advanced/ui-sdk-architecture.md` |
| DOC-03 | LEG-07 | planning/research/projection.md | explanation | docs/features/per-viewer-projection.md (раздел «Design rationale») | docs/ru/features/per-viewer-projection.md (раздел «Design rationale») | SLICE-21 | `grep -c 'Design rationale' docs/features/per-viewer-projection.md` → ≥ `1` (после rewrite) |
| DOC-04 | LEG-08 | planning/research/voice.md | explanation | docs/advanced/voice-design-notes.md | docs/ru/advanced/voice-design-notes.md | SLICE-21 | `test -f docs/advanced/voice-design-notes.md && test -f docs/ru/advanced/voice-design-notes.md` |
| DOC-05 | LEG-09 | planning/research/renderers.md | explanation | docs/advanced/cross-platform-rendering.md | docs/ru/advanced/cross-platform-rendering.md | SLICE-21 | `test -f docs/advanced/cross-platform-rendering.md && test -f docs/ru/advanced/cross-platform-rendering.md` |
| DOC-06 | WRK-127 | root/layering-rules.md `L7` ← root/test-strategy.md `TST-08` | — (не страница сайта — закрывается полнотой раздела 4 `COV-*` этого документа) | root/docs-plan.md §4 (COV-*) | root/docs-plan.md §4 (COV-*) | — | Полнота `COV-*` — Validation п. 5/6 этого item'а |
| DOC-07 | WRK-129 | root/structure.md §8.2 «содержание UPGRADING» ← `MOV-13` | — (корневой документ — НЕ входит в `PG-*`/`docs/**` по Scope Excluded этого item'а) | UPGRADING.md (владелец содержания — **P8.4**, `root/release-process.md` §7–9; см. раздел 6) | UPGRADING.md (единый файл, не двуязычный — вне системы паритета §5) | — | `find . -maxdepth 1 -name UPGRADING.md` — непусто после исполнения **P8.4** |
| DOC-08 | WRK-128 · TST-51 | root/contracts/semver-policy.md `SEM-23` | how-to | docs/guide/testing.md | docs/ru/guide/testing.md | SLICE-21 (частично) | `test -f docs/guide/testing.md && test -f docs/ru/guide/testing.md` |
| DOC-09 | WRK-132 | research/04-gap-list.md `GAP-19` | — (доказательство приёмки уже удовлетворено на дереве — правка страницы не требуется) | root/docs-plan.md §6 (запись о состоянии дерева) | root/docs-plan.md §6 (запись о состоянии дерева) | — | `grep -rlF 'pnpm' docs` → пусто (уже пусто на `45e14d5`, перепроверено этим item'ом) |

**Сноска к DOC-06/DOC-07/DOC-09.** Три строки несут одинаковое значение в обеих колонках путей
намеренно: их предмет — не страница `docs/**`, а закрытие через сам этот документ (`DOC-06`),
передача владения `P8.4` (`DOC-07`) либо уже выполненное условие (`DOC-09`); требование
«оба пути непусты» (Validation п. 4) выполняется буквально, требование паритета локалей (§5) к
ним не относится по построению — это не файлы сайта.

**Приём `WRK-130`/`WRK-131` — не строкой DOC-\*, а вердиктом `PG-\*`** (раздел 2: `PG-18` несёт
`WRK-130` в «Основании», `PG-17` несёт `WRK-131`) — легальная альтернатива по Implementation
Rules item'а («приём строки `WRK-*` вердиктом `PG-*` … равносилен строке `DOC-*`»).

## 4. Реестр покрытия `COV-*`

Join по устойчивым ID `root/baseline-surface.md` (P0.2) и классам `SEM-*`
(`root/contracts/semver-policy.md`, P2.7) — **23** класса (`SEM-01…SEM-23`, `grep -c '^| SEM-'
root/contracts/semver-policy.md` → `23` на `45e14d5`). Статус — `покрыт` либо
`не документируется: <причина>` из закрытого набора (`@internal` / снят вердиктом `drop` /
покрывается генерацией из снапшота).

| ID | Класс поверхности (SEM-*/SNAP-*) | Элементы (ID baseline-surface) | Страница-адресат | Статус |
|---|---|---|---|---|
| COV-01 | SEM-01 | `CON-01…21` | `reference/drivers.md` (`CON-09/10/11/12/20`) · `advanced/extending.md` (`CON-01/02/03/04/17`, + rewrite добавляет `CON-07/08/16/18/19/21`, `PG-21`) | покрыт (частично до rewrite `PG-21`; см. раздел 6 п. 1 для аудитории `SEM-04`) |
| COV-02 | SEM-02 | `FAC-01…10` | — | не документируется: покрывается генерацией из снапшота (`SNAP-02`, паритет докблок↔реализация машинный); использование иллюстрируется `guide/quick-start.md` и `features/*` без отдельного зеркала докблока (раздел 6 п. 1) |
| COV-03 | SEM-03 | `ChannelService/MessageService/ReactionService/PinService/ReadReceiptService` | `features/reactions-pins-mentions.md` (§Service API) · `features/presence.md` · `guide/quick-start.md` · `concepts/channels-and-messages.md` | покрыт |
| COV-04 | SEM-04 | 7 классов D86 (`PanelRegistry`, `ChatomDocument`, `MessageResource`, `SenderAuthorization`, `MessageExtensionResolver`, `ViewerProjection`, `Support\Config`) | — | не документируется: покрывается генерацией из снапшота (`SNAP-09`); аудитория — cross-package `forum`→`core` (`root/layering-rules.md`), не консьюмер приложения (раздел 6 п. 2) |
| COV-05 | SEM-05 | `EVT-01…19` | `reference/events-and-commands.md` (§Domain events) | покрыт |
| COV-06 | SEM-06 | `EventRegistry` (21 ключ) | `reference/events-and-commands.md` · `realtime/broadcasting.md` (консолидация в `reference/events-and-commands.md` после `split`, `PG-16`) | покрыт |
| COV-07 | SEM-07 | Конверт события/вебхука, `broadcastAs()` | `realtime/broadcasting.md` (§Broadcast event names & payloads) · `realtime/webhooks.md` (§Webhook event list) | покрыт |
| COV-08 | SEM-08 | `CFG-*`/`CFG-F-*`/`CFG-V-*` (27) | `guide/configuration.md` | покрыт (частично до rewrite `PG-05`: `CFG-20` `idempotency` отсутствует, `D90`) |
| COV-09 | SEM-09 | `RTE-*`/`RTE-F-*` (46) | `reference/rest-api.md` | покрыт (частично до rewrite `PG-18`: `RTE-20` `extensions.actions` отсутствует) |
| COV-10 | SEM-10 | Конверт ответа, курсор | `reference/rest-api.md` (§Cursor pagination) · `guide/quick-start.md` (§4) | покрыт |
| COV-11 | SEM-11 | `ERR-01…22` | `reference/rest-api.md` (§Error contract, §Exception → status table) | покрыт |
| COV-12 | SEM-12 | Публикуемые миграции, `table_names` | `guide/installation.md` (§Publish tags) · `guide/configuration.md` (§table_names) | покрыт |
| COV-13 | SEM-13 | 8 stub-файлов | `advanced/extending.md` (rewrite добавляет §Generator stubs and their contract, `PG-21`) | покрыт (после rewrite `PG-21`) |
| COV-14 | SEM-14 | `PUB-01/02` | `guide/installation.md` (§Publish tags) | покрыт |
| COV-15 | SEM-15 | `CMD-*`/`CMD-F-*` | `reference/events-and-commands.md` (§Console commands, §Forum package commands) | покрыт (частично до rewrite `PG-19`: `CMD-02` `chatom:make-extension` отсутствует) |
| COV-16 | SEM-16 | `ENUM-*`/`ENUM-F-*` (62 кейса) | `concepts/members-and-grants.md` (`MemberRole`) · `concepts/channels-and-messages.md` (`MessageStatus`/`MessageType`/`DeleteScope`) · `reference/events-and-commands.md` (`WebhookEvent`) · `features/forum.md` (forum enums) | покрыт |
| COV-17 | SEM-17 | `EXT-01…16` (13 не-`defer`) | `advanced/extending.md` (`EXT-01/05/06/07/13`) · `concepts/panels.md` (`EXT-02`, per-panel overrides) · `guide/configuration.md` (`EXT-03/04`) | покрыт |
| COV-18 | SEM-18 | `EXC-01…19` | `reference/rest-api.md` (§Exception → status table) | покрыт |
| COV-19 | SEM-19 | `MID-01` | `guide/installation.md` (§Step 4 — Resolve the acting user) | покрыт |
| COV-20 | SEM-20 | `SendMessageData`, `PushNotificationData`, `Panel`, `ChannelTypeDefinition`, `ExtensionTypeDefinition` | `concepts/panels.md` (Panel value object, `ChannelTypeDefinition`) · `guide/configuration.md` (`ExtensionTypeDefinition`) · `advanced/extending.md` (`SendMessageData` через `MessagePipe`) | покрыт |
| COV-21 | SEM-21 | `chatom.models`/`chatom.table_names` (10 моделей) | `guide/configuration.md` (§models, §table_names) | покрыт |
| COV-22 | SEM-22 | composer-имя, namespace, `SP-01…04`, границы PHP/Laravel | `guide/installation.md` (§Requirements, §Step 1) | покрыт |
| COV-23 | SEM-23 | 5 инфраструктурно-нейтральных реализаций (`ArrayPresenceStore` и др.) | `guide/testing.md` (новая страница, `DOC-08`, источники `WRK-128`+`TST-51`) | покрыт (после публикации `DOC-08`) |

Полнота — join пуст на `45e14d5` (Validation п. 5): каждый `SEM-XX` из
`root/contracts/semver-policy.md` найден строкой выше.

## 5. Двуязычный паритет локалей

**Паритет локалей проверяется командой, а не сборкой:** `ignoreDeadLinks` в
`docs/.vitepress/config.ts` не выставлен (`grep -c 'ignoreDeadLinks' docs/.vitepress/config.ts`
→ `0` на `45e14d5` — дефолт: сборка падает на мёртвых ССЫЛКАХ), но страница, существующая в EN
и отсутствующая в RU, мёртвой ссылкой не является (на неё просто никто не ссылается) — сборка
остаётся ЗЕЛЁНОЙ, а `i18nRouting` переписывает путь и отдаёт `404` при переключении языка
(`RAG:✅ 2026-07-26 — findings/P8-rag-release-docs-2026-07-26.md F6;
https://vitepress.dev/guide/i18n · https://vitepress.dev/reference/site-config`).

Команда проверки (дифф множеств путей, а не счёт):

```bash
diff <(git ls-files 'docs/*.md' 'docs/*/*.md' | grep -v '^docs/ru/' | sed 's|^docs/||' | sort) \
     <(git ls-files 'docs/ru/*.md' 'docs/ru/*/*.md' | sed 's|^docs/ru/||' | sort)
```

На `45e14d5` вывод ПУСТ — паритет точный (`21`/`21`). Задача этого item'а — не «починить», а
**не потерять** паритет на переносе `DOC-*` (разделы 2–3): каждая строка `DOC-*` и каждый
`PG-*`-вердикт `move`/`split`/`rewrite` несёт ОБА пути (EN и RU) одновременно, перенос в одну
локаль запрещён по построению.

**`REL-3` (D44) — где живёт проверка:** CI-релизный гейт, не сборка VitePress — адресат
**P8.3** (таблица `RG-*`, потребляет эту строку как готовый гейт, не переоткрывает форму
команды).

## 6. Порядок работ, границы и что сознательно не документируется до v1.0

**Порядок работ относительно `SLICE-*` (P7.2):** физическая правка страниц и докблоков —
`SLICE-21` (`WRK-130` докблок + пять `LEG-*` переездов); шесть `rewrite`/`split`-вердиктов этого
item'а (`PG-05`, `PG-09…14`, `PG-16…19`, `PG-21`) и четыре новые страницы (`DOC-01/02/04/05`,
`DOC-08`) вне реестра `SLICE-*` P7.2 (та фаза скоуп-исключает `docs/**`) — адресат исполнения:
**отдельный план работ по коду и докам** (Scope Included item'а, п. 6), очередь — после
`SLICE-21` (докблоки/переезды сначала, содержательные rewrite/split — вторым проходом, чтобы
`reference/*`-консолидация происходила на УЖЕ перенесённом дереве `planning/`).

**Что сознательно НЕ документируется до v1.0:**

1. **Полная сигнатура `Chatom\Facades\Chatom` (`SEM-02`) и семь классов D86 (`SEM-04`)** —
   охраняются машинно снапшотом (`SNAP-02`/`SNAP-09`); отдельного зеркала докблока сайт не
   несёт, аудитория `SEM-04` — cross-package `forum`→`core`, не консьюмер приложения (`COV-02`,
   `COV-04`).
2. **Содержание `UPGRADING.md`** (`WRK-129`, корневой документ) — НЕ страница `docs/**`,
   владелец содержания — **P8.4** (`root/release-process.md` разделы 7–9); эта карта фиксирует
   только приём маршрутизации P7.1, не назначает путь (`DOC-07`).
3. **`LICENSE`/`CONTRIBUTING`/CLA-DCO governance-документы** — корневые проектные документы, в
   реестр `PG-*` не входят (Scope Excluded), адресат **P8.4** (`GOV-*`, `REL-1`/D44).
4. **Внутренние пороги и baseline нагрузочного тестирования (`LG-*`/`THR-*`)** —
   `root/load-testing.md` есть артефакт ПЛАНА, а не потребитель-facing документация; консьюмеру
   гарантия видна через объявленный SLA, не через внутренний стенд.
5. **Клиентский SDK `clients/*` (TS) и его использование** — вне скоупа D1, отдельный
   пост-freeze трек; архитектурное обоснование (`LEG-06`) документируется explanation-страницей
   (`DOC-02`), но usage-доки самого SDK — не предмет этого плана.
6. **Внутреннее устройство приватных (`@internal`) методов размеченных классов** (объём
   разметки — `312` элементов, P2.7 §2.2) — по определению вне SemVer и вне документации;
   `@internal`-статус проверяется arch-тестом P5.2, не этой картой.

**Флип контракта.** Строка `root/docs-plan.md` в `## 7. Contracts` плана переходит
`draft → frozen` (владелец — **P8.1**, единственный производитель артефакта, D56).

**Строка в `## 6. Update Log` плана** — вносится закрывающей бухгалтерией item'а (§8 протокола
`plan-exec`/`plan-run`), не этим артефактом.
