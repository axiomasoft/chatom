<!-- plan-projection
projection: decision-archive
projection_version: v1
source_scope: decisions/
through: 2026-09-29/D51
inputs_sha256: 10915160584f680f09fce9604a307edcba379dfebc325d292292a5ee118664ee
generated_by: task plan-views decisions
-->

# Архив решений

> Не править руками: это генерируемый вид.

| ID | Date | Status | Items | Решение |
|:--|:--|:--|:--|:--|
| D01 | 2026-09-26 | superseded | P00.4, P02.1, P07.3, P14.4 | **Предложение (default, если владелец не ответит в P00.4):** Нет. 0.5.0 нигде не опубликован (Packagist/npm пусты, GitHub приватный — `artifacts/research-rag/http-01-registry-probes.md`); все переносы без алиасов; upgrade-путь 0.5→1.0 не делается; следующий тег — `1.0.0-rc.1`. |
| D02 | 2026-09-26 | superseded | P00.4, P02.1, P14.5 | **Предложение (default, если владелец не ответит в P00.4):** Composer `axiomasoft/chatom` (core) и `axiomasoft/chatom-<pkg>` (совпадает с GitHub org); npm scope `@chatom`. Регистрация Packagist vendor и npm org — owner-only действие (не default-ится; блокирует только P14.5). |
| D03 | 2026-09-26 | superseded | P00.4, P01.4, P12.2 | **Предложение (default, если владелец не ответит в P00.4):** PHP `^8.4` (CI 8.4, 8.5); Laravel `^12.0|^13.0`; Testbench `^10|^11`; Pest 5. Laravel 11 EOL (security до 2026-03-12), PHP 8.3 security-only; Pest 5 и Roave BC требуют PHP 8.4 (R-01, R-02). |
| D04 | 2026-09-26 | superseded | P00.4, P01.4, P07.6, P11.3 | **Предложение (default, если владелец не ответит в P00.4):** PostgreSQL 16/17 — основная (все гарантии конкурентности); MySQL 8.4 LTS — поддерживается с полным CI; SQLite — только dev/test, без гарантий конкурентности (явно в docs). |
| D05 | 2026-09-26 | superseded | P00.4, P02.3, P02.4, P08.5 | **Предложение (default, если владелец не ответит в P00.4):** Outbox (generic durable events + relay contract) — в core; `delivery` → `webhooks` + `broadcasting`; `push` удалить до реального драйвера (контракт PushDriver остаётся в core); `attachments` — плагин, core не знает об attachments; + `testkit`, `full` (см. `research/02-target-architecture.md` §2). |
| D06 | 2026-09-26 | superseded | P00.4, P03.1, P03.2, P04.1 | **Предложение (default, если владелец не ответит в P00.4):** Feature modules (`Chatom\Messages\…`) с публичным верхом модуля (Contracts/Data/Enums/Events/Exceptions) и `Internal\` под ним; ADR-0003 pilot становится нормой, bridge-классы удаляются. |
| D07 | 2026-09-26 | superseded | P00.4, P02.2, P03.1 | **Предложение (default, если владелец не ответит в P00.4):** `Chatom\` + закрытый список модулей; companion `X` владеет `Chatom\X\`; сегменты companions зарезервированы и запрещены в core (ownership gate). |
| D08 | 2026-09-26 | superseded | P00.3, P00.4, P03.3, P03.4, P03.5 | **Предложение (default, если владелец не ответит в P00.4):** `Panel`→`Space` (docs: «chat space»; `SpaceProvider`, `SpaceRegistry`, config `chatom.spaces`, колонка `space`); `Chatable`→`Actor`; `participants`→`members`; `voice`→`voice-message`; config `extensions`→`nodes`; `OperationReceipt`→`IdempotencyReceipt`; `PanelTablesBuilder` удаляется (schema steps). Полный список — P00.3 glossary. |
| D09 | 2026-09-26 | superseded | P00.4, P04.2, P04.4 | **Предложение (default, если владелец не ответит в P00.4):** Нет: `*View`/`*Result` immutable DTO; Eloquent — internal; `#[Spi]` base-модели для override через `Space::models()` с контрактом «только документированные колонки/связи». |
| D10 | 2026-09-26 | superseded | P00.4, P07.2, P07.5 | **Предложение (default, если владелец не ответит в P00.4):** Laravel `migrations` — единственный журнал; детерминированные тонкие миграции на (space×component×step); `chatom:schema:sync|status|doctor|repair` (R-05). |
| D11 | 2026-09-26 | superseded | P00.4, P10.1, P10.2, P10.3 | **Предложение (default, если владелец не ответит в P00.4):** Events: CloudEvents 1.0 structured JSON + `chatom*` extensions (R-08). Webhooks: Standard Webhooks v1 (R-07). Errors: RFC 9457 problem+json с `code`. |
| D12 | 2026-09-26 | superseded | P00.4, P02.7, P08.6 | **Предложение (default, если владелец не ответит в P00.4):** Один npm-пакет на Composer-пакет, колоцирован в `packages/<pkg>/js`, подпути `.`(headless) `./vue` `./react`; pnpm workspace; lockstep-версии с Composer; widget — подпуть `@chatom/core/widget` + prebuilt asset (R-12). |
| D13 | 2026-09-26 | superseded | P00.4, P14.3 | **Предложение (default, если владелец не ответит в P00.4):** Монорепо — источник истины; read-only split repos `axiomasoft/chatom-*` через `danharrin/monorepo-split-github-action`; lockstep версии; npm publish из CI с provenance (R-11). |
| D14 | 2026-09-26 | superseded | P00.4, P08.4 | **Предложение (default, если владелец не ответит в P00.4):** Да — как самый крупный плагин и доказательство SPI; UI только Vue в 1.0. |
| D15 | 2026-09-26 | superseded | P00.4, P08.6 | **Предложение (default, если владелец не ответит в P00.4):** Да для core UI kit (`@chatom/core/react`); для плагинов — Vue обязательно, React-подпуть объявляется только если реализован. |
