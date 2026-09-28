### P04.3 — Исключения и `ErrorCode`

**Intent:** Каждое исключение chatom несёт стабильный машинный код (`errorCode()`, строка = wire `code`) и транспортно-нейтральную категорию
(`ErrorCategory`); ядро знает только свои коды, companions — свои `<slug>.<code>`; одна карта category→HTTP; все исключения классифицированы `#[Api]`.

**Why:** P04 phase contract (иерархия `ChatomException` с `ErrorCode`, одна карта для PLAN3.P10); CLAUDE.md «core transport-agnostic»; архитектура §1.1
(core не знает companions) — сейчас `ErrorCode` содержит коды attachments; F-P04-01 (forum-исключение не зарегистрировано → падение рендера).
`InvalidCommandException` нужен DTO P04.2 → порядок D-P04-01. Review light: механическая миграция по образцу с тестом уникальности.

**Scope Included:** `Errors\Enums\{ErrorCategory,ErrorCode}`, `Errors\Exceptions\{ChatomException,InvalidCommandException}`; 41 исключение (§3.8 досье) на
новом конструкторе через фабрики + `#[Api(since: '1.0')]`; transition-исключения без `outcome`; `*TransitionCode` (6) → `Internal\Enums` (relayout);
`AttachmentsErrorCode`, `VoiceMessageErrorCode`, `ForumErrorCode`; `ErrorStatus::http(ErrorCategory)`, `HttpError`, `renderChatomException`;
удаление `ErrorRegistry` и `Plugins\Legacy\ProvidesErrorCode`; `tests/Arch/ErrorCodesTest.php`; forum на `$e->is(...)`; TS union; docs кодов; golden через карту.

**Scope Excluded:** problem+json/RFC 9457 и OpenAPI (PLAN3.P10); регистрация companion-кодов графом плагинов (PLAN3.P08); переименование классов исключений (суффикс сохраняется, D-P04-07).

**Inputs:** `phases/P04/P04.1.state.md` (гейт/манифест) · `research/P04-design.md` (§3.6, §3.8, §3.9, §4 P04.3, §5 D-P04-07) · `artifacts/P04-design/examples.md` (§P04.3-errors) ·
`artifacts/P04-design/code/packages/core/src/Errors/Exceptions/ChatomException.php` · `artifacts/P04-design/code/packages/core/src/Errors/Exceptions/InvalidCommandException.php` · `artifacts/P04-design/code/packages/core/src/Errors/Enums/ErrorCategory.php` · `artifacts/P04-design/code/packages/core/src/Errors/Enums/ErrorCode.php` · `artifacts/P04-design/facts/kernel-worked-example.php` · `artifacts/P04-design/facts/kernel-worked-example.out` · `artifacts/P04-design/classification-p04.tsv` (item P04.3) ·
`artifacts/P03-design/scripts/relayout.php` · `research/P04-design-rag.md` (E4)

**Files:** `packages/core/src/Errors/**`; `packages/*/src/**/Exceptions/*.php`; `packages/core/src/*/Enums/*TransitionCode.php` → `…/Internal/Enums/`;
`packages/attachments/src/Enums/AttachmentsErrorCode.php`; `packages/voice-message/src/Enums/VoiceMessageErrorCode.php`; `packages/forum/src/Enums/ForumErrorCode.php`;
`packages/core/src/Http/Internal/Contract/{ErrorStatus,HttpError}.php`; `packages/core/src/ChatomServiceProvider.php`; `packages/core/src/Plugins/Legacy/ProvidesErrorCode.php` (удалить) и реализации;
forum-файлы с `MessageTransitionCode`; `packages/attachments/src/**/ValidateAttachments.php`; `tests/Arch/ErrorCodesTest.php`; `tests/Golden/rename-map.json`;
`packages/core/js/src/types.ts`; `docs/reference/{rest-wire,rest-api}.md`; `docs/features/attachments-and-search.md`; `tests/Arch/api-classification-baseline.json`; `packages/*/resources/contracts/php-api.json`.

**Required Reads:** 1) `plans/2026.09.26-№1-CHATOM-STABLE-API/research/P04-design.md` (§3.6, §3.8, §4 P04.3, D-P04-07);
2) `plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P04-design/examples.md` (§P04.3-errors);
3) `plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P04-design/code/packages/core/src/Errors/Exceptions/ChatomException.php`;
4) `packages/core/src/Errors/Internal/Services/ErrorRegistry.php`; 5) `packages/core/src/Http/Internal/Contract/ErrorStatus.php`;
6) `packages/core/src/ChatomServiceProvider.php` (`renderChatomException`); 7) `scripts/golden.php` (`apply-map`/`check-map`)

**Implementation Rules:**
- Категория каждого кода ядра = прежний HTTP-статус (§3.6) → статусы и golden для кодов ядра не меняются.
- Контекст исключений — только идентификаторы/лимиты (guard `ChatomException` не ослаблять).
- Companion-коды — только в enum своего пакета, значения `<slug>.<code>`; ядро не содержит companion-кодов.
- Golden меняется только картой (2 записи attachments), не перезаписью.
- Перемещения `*TransitionCode` — `relayout.php` (`$A/relayout-P04.3.csv`), не вручную.

**Code Guidance:** код ядра — `code/…/Errors/**`, подкласс/transition/companion/HTTP/тест — `examples.md §P04.3-errors`; worked example — `kernel-worked-example.out`.

**Validation:**
- `$PHP84 vendor/bin/pest tests/Arch/ErrorCodesTest.php` → passed (уникальность, префиксы, категории; кодов > 40).
- `git grep -n "ErrorRegistry\|ProvidesErrorCode\|attachment_too_large\|attachments_disabled" -- packages tests/Arch docs ':!docs/**/CHANGELOG*'` → пусто.
- `$PHP84 vendor/bin/pest tests/Arch/ApiClassificationTest.php` → passed; baseline без строк R2 `…\Exceptions\…`, `ErrorCode`, `*TransitionCode`.
- `$PHP84 php scripts/generate-api-manifest.php --check` → exit 0 (после генерации).
- `$PHP84 composer check`, `$PHP84 composer test:packages`, `$PHP84 composer test:golden` + `php scripts/golden.php check-map` → зелёные;
  `$NODE24 pnpm -r typecheck && $NODE24 pnpm -r test && $NODE24 pnpm -r build` → зелёные; `php scripts/docs-claim-gate.php` → OK.
- Review light: self-check по §4 P04.3 + affected tests в той же сессии.

**Deliverables:** иерархия исключений с кодами/категориями, companion-коды, одна HTTP-карта, тест уникальности, синхронные TS/docs/golden.
