# 13 — Проверка дизайна после P06, 2026-09-30

**Технический результат: RED — 1 Major, 2 Minor. Официальный Task audit verdict не зарегистрирован.**

Owner invocation: `$ task:plan-audit 2026.09.26-№1-CHATOM-STABLE-API design`.
Candidate fingerprint: `4a3b84bcddca91c198c624856ee0e9fabedfaa35631ddde7978d47fa2f58066e` (последний `finalize-design --finish`, пересчитан независимо текущим runtime).
Reviewer: текущий Codex root, `gpt-6.1-sol`; отдельный frontier/xhigh actor не заявляется. Предыдущий root выполнял finish/bookkeeping, а не независимое frontier review. Новая проверка остаётся read-only техническим отчётом с раскрытой route/independence limitation.

## DA13-01 — Major: обязательная Validation P07 осталась на старых путях тестов

Owning scope: PLAN1.P07.1, PLAN1.P07.3, PLAN1.P07.4 и phase-level P07 Validation.

- `phases/P07/P07.1.md:65`: требует `tests/Unit/ConfigurationCompilerTest.php`. Этот файл отсутствует; существующая suite — `tests/Integration/ConfigurationCompilerTest.php`, включая legacy storage/alias collision cases. Files P07.1 также указывает старый путь с пояснением «строка коллизии».
- `phases/P07/P07.3.md:72` и `:73`: требуют `tests/Feature/OperationReceiptStoreTest.php`; такого файла нет. Фактическая suite — `packages/core/tests/Feature/IdempotencyReceiptStoreTest.php`.
- `phases/P07/P07.3.md:73`, `phases/P07/P07.4.md:62`, `phases/P07/P07.md:103`: требуют отсутствующие `tests/Feature/Evidence`, `tests/Feature/Poll`, `tests/Feature/Forum`. Существующие suites расположены в `packages/core/tests/Feature/Evidence`, `packages/poll/tests/Feature`, `packages/forum/tests/Feature`; cross-package forum/poll cases остаются в root Integration.

Evidence: `artifacts/design-audit-2026-09-30/validation-paths.json`, `rg --files packages tests`, перечисленные нормативные строки. Это именно существующие regression suites, а не ещё не созданные Schema tests P07. План не объявляет обратный перенос этих suites и должен сохранять package-owned test harness P02.6. Команды не исполнят требуемый набор проверок при выполнении заявленного scope. Whole-plan lint и dry bundle этого не обнаруживают.

Correction: заменить ссылки фактическими suite paths и командами соответствующего harness (включая isolated package configuration/vendor там, где это требуется), сохранить regression coverage/PG/MySQL requirements. Не создавать пустые compatibility tests и не снижать acceptance.

## DA13-02 — Minor: интеграционная proof D-P07-28 устарела относительно завершённой P06

Owning scope: PLAN1.P07.1 supporting evidence.

`artifacts/P07-design/facts/p05-schema-integration-proof.php:52` вставляет дополнительный promoted `$pipelines`, хотя delivered `RuntimeDefinitions` уже содержит typed `CompiledPipelines $pipelines`. На текущем дереве точная команда `php8.4 .../p05-schema-integration-proof.php` завершилась exit 255: **Redefinition of parameter $pipelines**. Лог сохранён в `artifacts/design-audit-2026-09-30/p05-schema-integration-proof.log`.

Скрипт также предполагает прежние cache anchors `FORMAT = 1` и raw `context->toArray()` (`:64–66`), тогда как delivered P06 имеет FORMAT 2 и codec-encoded context. Замена только дублированного параметра недостаточна; compiler replacements также добавляют synthetic pipelines поверх существующего typed output/named argument.

Proof — историческое evidence 2026-09-29, и её прежний PASS сохраняет значение для того дерева. Падение сейчас не доказывает product regression или дефект будущего loader. Но P07.1 по-прежнему потребляет её как вход, а examples называют её proof на реальной форме P05. Correction: сохранить исторические captures, явно обозначить pre-P06 applicability либо добавить отдельную current-tree proof с реальными CompiledPipelines; будущая полноценная loader/cache acceptance P07.1 остаётся обязательной. Не переобозначать старый `.out` как свежий прогон.

## DA13-03 — Minor: пример CompileContext/cache-version не учитывает delivered P06

Owning scope: PLAN1.P07.1 normative examples, D-P07-28.

`artifacts/P07-design/examples.md:24–26` даёт полный after-constructor без уже существующих `stages` и `unsafePipelineReplacements` из `packages/core/src/Configuration/Data/CompileContext.php`. `examples.md:100` требует bump FORMAT 1 → 2, хотя `DefinitionsCache.php:18` уже FORMAT 2. Нормативная prose в том же разделе требует сохранить P06 declarations/constructor fields; поэтому это противоречивый пример, а не доказанная потеря pipeline данных в продукте.

Correction: синхронизировать constructor skeleton с текущей формой P06, добавив identities/prefixes после существующих аргументов; определить cache transition от текущего FORMAT 2 и тест реального previous-format cache. Сохранить codec-safe context encoding и unsafe override cache refusal. Не утверждается, что неизменённый номер сам по себе вызовет неправильную hydration: новый `schema_components` fingerprint input уже может дать miss.

## Проверенная структура и неизменённые seams

Canonical Task runtime: 8 фаз, 47 item contracts/routing entries, **32 exact execution-sheet rows**, lint **0 errors / 0 warnings**, declared supporting artifacts complete, **6/6 P07 bundles dry-render + schema-valid**. Bundles не материализованы, execution не запускался. Полный вывод — `artifacts/design-audit-2026-09-30/structural-verification.json`.

Проверены все фазы/контракты/маршруты структурно; смысловой changed-risk delta — текущие P06 completion/closure, P07.1–P07.6, D-P07-28 и delivered ConfigurationCompiler/RuntimeDefinitions/DefinitionsLoader/DefinitionsCache/CompileContext. Неизменённые архитектурные решения и прежние proofs переиспользуют `findings/10-post-p00-design-audit.md`, `findings/11-post-p05-design-audit.md`, `findings/12-p07-design-integration-audit.md`; их GREEN не переносится на текущий fingerprint.

Связь reference `schema` / typed `compiledSchema`, static app registration до boot, transient factory с CompiledSections, pure stage-2, codec-safe/source input fingerprint, empty-registry forum transition до atomic B07-C остаётся явно определённой. Required B07-C сохраняет общую Validation/full-review до первого close. Doctor/repair сохраняют fail-closed `unverified` boundary; PG/MySQL proof и fresh≡upgraded остаются product acceptance, не объявлены выполненными этим review.

Pure `schema-worked-example.php`: exit 0, exact match с `.out`. Результат/actual/stderr сохранены в artifact directory. Broad Composer/package/client/DB suites и future product tests не запускались: продукт не менялся, новый материал — design-only delta. Исторические product write-site attestation не восстановлены этим review.

## Route refusal и официальный gate

Adapter-owned capture для exact invocation завершился exit 2: `ROUTE_LAUNCH_MISMATCH: expected exactly one Codex model-class mapping for 'gpt-6.1-sol', observed 0`. Evidence: `artifacts/design-audit-2026-09-30/route-refusal.json`.

`task-plan-audit/command.md` требует capture **до первой product-journal mutation** и предписывает: «A non-zero exit is ROUTE-UNVERIFIABLE; do not start or mutate the product item». Поэтому audit in-progress/terminal событие, официальный RED/GREEN, status/handoff/receipt не переписаны. Технический RED выше — результат сохранённой проверки, не утверждение о зарегистрированном Task verdict. Продукт и все нормативные design carriers оставлены byte-identical; текущий design-gate остаётся `PLAN_DESIGN_AUDIT_MISSING` на 4a3b84bcddca91c198c624856ee0e9fabedfaa35631ddde7978d47fa2f58066e.

## Одна owning continuation

`task:plan-design 2026.09.26-№1-CHATOM-STABLE-API P07` — конкретная design-required поправка DA13-01–03, затем finish. В этом audit scope исправления и successor не выполнялись. После нового finish потребуется независимый audit нового fingerprint с корректным provider binding; исполнение P07.1 до него не предлагается. Существующий shared handoff сохраняет `audit-design: task:plan-audit 2026.09.26-№1-CHATOM-STABLE-API design`; этот route-rejected dispatch не создаёт ложный terminal receipt.
