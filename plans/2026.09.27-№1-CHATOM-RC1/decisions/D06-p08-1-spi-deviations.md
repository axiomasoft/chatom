---
id: D06
date: 2026-10-02
status: accepted
item: P08.1
items: [P08.1, P08.4]
supersedes: []
superseded_by: null
---
# D06 — P08.1: отклонения SPI от §Ex-1/§Ex-4 (D-P08-X1…X6)

**Actor:** executor claude-code/claude-opus-5-5/high (`task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.1`), по правилу item-контракта
«отклонение сигнатуры — только через новый `decisions/D##-*.md` с пометкой `D-P08-X`».
**Evidence:** RAG:— `tests/Arch/Support/ApiSurface.php::leak()` (R5: `#[Spi]`-сигнатура не может называть `\Internal\`-тип);
`packages/core/src/Operations/Internal/Pipeline/Contracts/ReceiptPolicy.php` (сигнатуры на `Internal\Data\{ReceiptIntent,ReceiptCompletion,ReceiptResult}`,
`ReceiptResult::$receipt` — Eloquent-модель `Internal\Models\IdempotencyReceipt`, `ReceiptIntent::$fingerprint` — `Internal\Services\OperationFingerprint`);
`artifacts/P08-design/examples.md` §Ex-4 (тип `OperationResult` назван, но не определён);
`packages/core/src/Channels/Data/ChannelTypeDefinition.php` (VO без ключа типа); `tests/Arch/glossary-forbidden.json` правило M01
(`Participant` запрещён, «use Member»), `tests/Arch/GlossaryTest.php`.

## Solution

1. **D-P08-X1 — публичный `ReceiptPolicy` на публичных VO.** Перенос внутреннего интерфейса «как есть» в `Chatom\Operations\Contracts`
   невозможен без публикации receipt-модели, fingerprint-сервиса и трёх internal DTO (нарушение R5 и рост SemVer-поверхности хранилища).
   Публичный `Chatom\Operations\Contracts\ReceiptPolicy` (`#[Spi(IMPLEMENT)]`) сохраняет три метода и их смысл, но на публичных VO:
   `intent(OperationContext): ?Operations\Data\ReceiptRequest` (target key, client key, массив fingerprint-интента — core хэширует его
   версией D19 v1), `completion(OperationContext): Operations\Data\ReceiptResource` (тип/id ресурса; outcome `created|unchanged` core
   выводит из `changed()`), `replay(OperationContext, Operations\Data\ReceiptReplay)` (код + тип/id ресурса). Внутренний
   `Operations\Internal\Pipeline\Contracts\ReceiptPolicy` остаётся для `message.send`/`node.act`; `OperationRunner` оборачивает публичную
   политику внутренним адаптером, поэтому receipts/tx у plugin operations — тот же `StoreReceiptGate` (вариант (a) §4.1).
2. **D-P08-X2 — `Operations\Data\OperationResult`.** `#[Spi(CALL)]` readonly-результат `Operations::run()`: id операции, id запуска,
   `ReceiptCode` (`created|unchanged|replayed`) и факты blackboard (`fact(class-string)`), чтобы контроллер плагина отдавал результат
   без доступа к internal-контексту.
3. **D-P08-X3 — конфиг-пишущие legacy-швы.** `LegacyRegistration::{spaceModels,defaultDriver,channelType,extension,space}` в P08.1
   продолжают писать host-config по правилу «явная настройка хоста выигрывает» (их потребители — секции конфигурации, путь чтения один);
   в `LegacyBridge` переходят швы с отдельным путём чтения (tags/bindings): config sections, schema components, stages, features и
   capability evaluators, message contributors, purge participants, outbox consumers, pruners, health checks, space entities, telemetry
   labels. Конфиг-пишущие швы исчезают вместе с переводом companions на registrar (P08.3–P08.5; `extension` — P08.2).

4. **D-P08-X4 — `PluginRegistrar::channelType(string $key, ChannelTypeDefinition $type)`.** `ChannelTypeDefinition` не содержит
   имени типа (реестр ключуется именем из `chatom.channel_types`), поэтому сигнатура §Ex-1 с одним аргументом не позволяет
   зарегистрировать тип; ключ — отдельный первый аргумент. Явная настройка хоста `chatom.channel_types.<key>` и core-presets выигрывают.
5. **D-P08-X5 — `MessagePurgeMember` вместо `MessagePurgeParticipant`.** Гейт глоссария M01 запрещает `Participant` в коде
   (замена — `Member`); переименование §Ex-1 таблицы и метод registrar сохраняют имя шва: `Chatom\Messages\Contracts\MessagePurgeMember`,
   `PluginRegistrar::purgeMember()`. Смысл и сигнатуры методов интерфейса не меняются.

6. **D-P08-X6 — Validation-grep `Plugins\\Legacy` читается как namespace `Chatom\Plugins\Legacy\`.** Буквальная команда
   `grep -rn "Plugins\\\\Legacy" packages tests` совпадает и с `Chatom\Plugins\LegacyRegistration`, который Scope Excluded P08.1
   оставляет до P08.5; runbook P08.5 (`research/P08-design.md` §4.5 п.5) проверяет `LegacyRegistration\|Plugins\\\\Legacy`
   раздельно, то есть в P08.1 цель проверки — удалённый namespace пяти швов. Проверка исполнена как
   `grep -rn "Plugins\\\\Legacy\\\\" packages tests` → пусто (`artifacts/P08.1-execution/checks/greps.log`).

## Why

R5 гейт классификации — нормативный инвариант PLAN2.D24 (как и гейт глоссария для X5); публикация receipt-хранилища ради plugin-операций противоречит границе
«пакет не пишет в чужие таблицы» и раздувает 1.0-поверхность. Поведенческий acceptance §Ex-4 (created/replayed/rollback, outbox один,
единый runner) не меняется.

## Consequences

`docs/advanced/plugins.md` (SPI reference), `php-api.json`; P08.4 (forum-операции) реализует публичный `ReceiptPolicy` для
`forum.create-topic`.
