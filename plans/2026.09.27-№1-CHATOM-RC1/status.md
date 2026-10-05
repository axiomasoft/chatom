<!-- plan-projection
projection: status-view
projection_version: v1
source_scope: plan core + phases + journal
through: 2026-10-05
inputs_sha256: fc4842b3ac8a52bdd76ad3681642d67db2c69329612d44101d176407fd99ee0f
generated_by: task plan-views status
-->

# Plan status

> Do not manipulate by hand: this is a generated view.

## 0. Meta

| Field | Meaning |
|:--|:--|
| Version | — |
| Status | 🟡 In progress |
| Last Updated | 2026-10-05 |

## 4. Phase Index & Status Board

| Phase | Title | Items 🟢/total | Status |
|:--|:--|:--|:--|
| P08 | Плагинная модель, lifecycle расширений, testkit | 9/9 | 🟢 Done |
| P09 | Security hardening | 6/6 | 🟢 Done |
| P10 | Wire-контракты и TS-клиенты | 7/7 | 🟢 Done |
| P11 | Performance envelope | 0/5 | ⬜ Not started |
| P12 | Quality convergence («идеальная кодовая база») | 0/5 | ⬜ Not started |
| P13 | Документация и DX | 0/5 | ⬜ Not started |
| P14 | Релизная квалификация 1.0.0-rc.1 | 0/5 | ⬜ Not started |

## Phase P08

| ID | Title | Status | Updated |
|:--|:--|:--|:--|
| P08.1 | Plugin/Manifest/Registrar SPI + компилятор графа + кэш + disable | 🟢 Done | 2026-10-02 |
| P08.2 | Nodes: NodeDefinition, codecs/upgraders, UnknownNode, eager upgrade команда | 🟢 Done | 2026-10-02 |
| P08.3 | Перевод attachments + voice-message (включая финальные SPI вместо временных точек PLAN2.P02) | 🟢 Done | 2026-10-03 |
| P08.4 | Перевод poll, forum | 🟢 Done | 2026-10-03 |
| P08.5 | Перевод webhooks, broadcasting, presence, search; удаление LegacyRegistration | 🟢 Done | 2026-10-03 |
| P08.6 | Frontend registry в `@axiomasoft/chatom` + плагинные фабрики в JS-пакетах | 🟢 Done | 2026-10-03 |
| P08.7 | Testkit (PHP+JS) | 🟢 Done | 2026-10-03 |
| P08.8 | `examples/acme-badge` + CI-доказательство + docs «Writing a plugin» | 🟢 Done | 2026-10-03 |
| P08.9 | Agent SPI (боты-участники) + пример бота из отдельной таблицы | 🟢 Done | 2026-10-03 |

## Phase P09

| ID | Title | Status | Updated |
|:--|:--|:--|:--|
| P09.1 | Egress profiles, metadata deny-list, privileged ability + audit | 🟢 Done | 2026-10-03 |
| P09.2 | Secret store + no-leak сканеры + ротация | 🟢 Done | 2026-10-03 |
| P09.3 | Voice-message probe + attachments lifecycle hardening | 🟢 Done | 2026-10-03 |
| P09.4 | Негативная матрица авторизации (генерируемая) | 🟢 Done | 2026-10-03 |
| P09.5 | Fuzz/property тесты + CI security гейты + SECURITY.md | 🟢 Done | 2026-10-04 |
| P09.6 | Review P09 | 🟢 Done | 2026-10-04 |

## Phase P10

| ID | Title | Status | Updated |
|:--|:--|:--|:--|
| P10.1 | CloudEvents envelope v1 + ActorRef/origin + схемы событий по пакетам | 🟢 Done | 2026-10-04 |
| P10.2 | Standard Webhooks v1 подпись/заголовки + whsec + dual signature | 🟢 Done | 2026-10-04 |
| P10.3 | problem+json + OpenAPI по пакетам + агрегатор + conformance маршрутов | 🟢 Done | 2026-10-04 |
| P10.4 | Генерация TS-типов, удаление ручных wire-типов, AsyncAPI | 🟢 Done | 2026-10-04 |
| P10.5 | Клиенты: CE-envelope, unknown-event, recovery, lint/publint/attw/size, поверхности | 🟢 Done | 2026-10-05 |
| P10.6 | Wire versioning policy + docs + reconciliation | 🟢 Done | 2026-10-05 |
| P10.7 | Review P10 | 🟢 Done | 2026-10-05 |

## Phase P11

| ID | Title | Status | Updated |
|:--|:--|:--|:--|
| P11.1 | Окружение, датасеты, формат результатов | ⬜ Not started | — |
| P11.2 | Профили + сбор метрик; baseline прогон | ⬜ Not started | — |
| P11.3 | Query-plan регресс-тесты | ⬜ Not started | — |
| P11.4 | Проверка гипотез hotspots + доказанные исправления | ⬜ Not started | — |
| P11.5 | CI-гейт + публикация envelope | ⬜ Not started | — |

## Phase P12

| ID | Title | Status | Updated |
|:--|:--|:--|:--|
| P12.1 | PHPStan max+strict по пакетам (серия по размеру: search, presence, broadcasting, voice-message, poll, attachments, webhooks, testkit, forum, core) | ⬜ Not started | — |
| P12.2 | Type coverage + Rector-наборы | ⬜ Not started | — |
| P12.3 | Mutation per package + пороги + CI | ⬜ Not started | — |
| P12.4 | Гигиена комментариев/стиля + dead code | ⬜ Not started | — |
| P12.5 | JS lint/knip/coverage + Roave BC подготовка + reconciliation | ⬜ Not started | — |

## Phase P13

| ID | Title | Status | Updated |
|:--|:--|:--|:--|
| P13.1 | IA + генераторы reference + CI актуальности | ⬜ Not started | — |
| P13.2 | Tutorials/how-to/concepts под новую архитектуру | ⬜ Not started | — |
| P13.3 | Plugin author guide + testkit docs + acme-badge walkthrough | ⬜ Not started | — |
| P13.4 | Per-package README/docs, CHANGELOG-процесс, CONTRIBUTING, policies | ⬜ Not started | — |
| P13.5 | DX: ошибки компиляции, `chatom:about`, Boost skill | ⬜ Not started | — |

## Phase P14

| ID | Title | Status | Updated |
|:--|:--|:--|:--|
| P14.1 | Candidate freeze + manifest + инвалидация | ⬜ Not started | — |
| P14.2 | Package combination matrix (PHP/Laravel/DB/JS) | ⬜ Not started | — |
| P14.3 | BC baseline + release tooling dry-run | ⬜ Not started | — |
| P14.4 | Release notes + readiness verdict | ⬜ Not started | — |
| P14.5 | [OWNER-GATE] Публикация (manual, вне обычного исполнения) | ⬜ Not started | — |

## 6. Update Log

| Date | Who (role/model) | What |
|:--|:--|:--|
| 2026-09-27 | claude-opus-5-5/high | plan-design · no-op · top layer authored: P08-P14 skeletons transferred from PLAN2 without renumbering (PLAN2.D33, rolling design) |
| 2026-10-01 | claude-code/claude-opus-5-5/high | plan-design · no-op · Design finalized; execution has not started. |
| 2026-10-01 | claude-code/claude-opus-5-5/high | plan-design · no-op · Design finalized; execution has not started. |
| 2026-10-02 | claude-code/claude-opus-5-5/high | plan-design · no-op · Design finalized; execution has not started. |
| 2026-10-02 | claude-code | plan-run · in-progress · — |
| 2026-10-02 | claude-code/claude-opus-5-5/high | plan-run · closed-green · P08.1 GREEN: Plugin SPI, graph compiler + cache, plugin operations, DriverFactory; check/packages/golden/PG/MySQL green. D06 X1-X6. review: claude-code/claude-opus-5-5 GREEN. Notes: artifacts/P08.1-execution/completion.md.
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-02 | claude-code/claude-sonnet-5-5/xhigh | plan-run · in-progress · — |
| 2026-10-02 | claude-code/claude-sonnet-5-5/xhigh | plan-run · closed-green · note abbreviated; full text: journal.jsonl:8 |
| 2026-10-02 | claude-code/claude-sonnet-5-5/high | plan-run · in-progress · — |
| 2026-10-03 | claude-code/claude-sonnet-5-5/high | plan-run · closed-green · P08.3 GREEN: attachments + voice-message are plugins, core attachments-free, residue emptied; check/packages/golden green. D08 defers review: review: deferred (D08). Notes: artifacts/P08.3-execution/completion.md.
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-03 | claude-code/claude-sonnet-5-5/xhigh | plan-run · in-progress · — |
| 2026-10-03 | claude-code/claude-sonnet-5-5/xhigh | plan-run · closed-green · P08.4 GREEN: poll+forum plugins, 10 forum operations, D09 SPI barrier; review: deferred (D10). Notes: artifacts/P08.4-execution/completion.md.
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-03 | codex/gpt-6.1-sol/high | plan-run · in-progress · — |
| 2026-10-03 | codex/gpt-6.1-sol/high | plan-run · closed-green · note abbreviated; full text: journal.jsonl:14 |
| 2026-10-03 | codex | plan-run · in-progress · — |
| 2026-10-03 | codex/gpt-6.1-sol/high | plan-run · closed-green · P08.6 GREEN. Validation: artifacts/P08.6-execution/completion.md. Heavy review deferred by owner.
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-03 | codex | plan-run · in-progress · — |
| 2026-10-03 | codex/gpt-6.1-sol/high | plan-run · closed-green · P08.7 GREEN. Validation: artifacts/P08.7-execution/completion.md. Heavy review deferred by owner.
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-03 | codex | plan-run · in-progress · — |
| 2026-10-03 | codex/gpt-6.1-sol/high | plan-run · closed-green · P08.8 GREEN. Validation: artifacts/P08.8-execution/completion.md. review: xai/grok-4.7 GREEN
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-03 | codex | plan-run · in-progress · — |
| 2026-10-03 | codex/gpt-6.1-sol/high | plan-run · closed-green · P08.9 GREEN. Validation: artifacts/P08.9-execution/completion.md. review: xai/grok-4.7 GREEN
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-03 | codex/gpt-6.1-sol/high | plan-close · in-progress · Inline phase close after P08.9; all nine items GREEN and phase gate allows direct close. |
| 2026-10-03 | codex/gpt-6.1-sol/high | plan-close · closed-green · P08 GREEN, inline close after P08.9. Evidence: artifacts/P08.9-execution/phase-validation.md; phase-assurance.json; phase-close-gate.json. |
| 2026-10-03 | claude-code/opus/high | plan-design · no-op · Design finalized; execution has not started. |
| 2026-10-03 | claude-code/opus/high | plan-design · no-op · Design finalized; execution has not started. |
| 2026-10-03 | claude-code/opus/high | plan-design · no-op · Design finalized; execution has not started. |
| 2026-10-03 | codex/gpt-6.1-sol | plan-run · in-progress · — |
| 2026-10-03 | codex/gpt-6.1-sol/xhigh | plan-run · closed-green · P09.1 GREEN; Grok 4.7/high RED -> repaired NAT64/6to4 -> GREEN. Checks GREEN; negative control 37 expected failures. Completion: artifacts/P09.1-execution/completion.md. Commit 978e262d.
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-03 | codex | plan-run · in-progress · — |
| 2026-10-03 | codex/gpt-6.1-sol/high | plan-run · closed-green · P09.2 GREEN: 1071 root tests, 178 webhooks, six no-leak paths; negative control detected. Native opaque key, transactional rotation and audit; API/docs generated. Grok review pending separately.
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-03 | codex | plan-run · in-progress · — |
| 2026-10-03 | codex/gpt-6.1-sol/high | plan-run · closed-green · P09.3 implementation and required validation GREEN; owner-requested independent Grok review pending.
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-03 | codex | plan-run · in-progress · — |
| 2026-10-03 | codex/gpt-6.1-sol/high | plan-run · closed-green · Matrix 602 passed; root check 1673 passed/37 skipped. Coverage negative and all sensitivity controls green. Completion/limits: artifacts/P09.4-execution/. Authorized scope complete; Grok review separate.
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-04 | grok/grok-4.7/high | plan-run · in-progress · — |
| 2026-10-04 | grok/grok-4.7/high | plan-run · closed-green · P09.5 GREEN. Fuzz 601+2001, audits, gitleaks, composer check 2274 passed. NUL deny, gitleaks allowlist, audit --no-plugins. Completion: artifacts/P09.5-execution/completion.md.
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-04 | codex/gpt-6.1-sol/xhigh | plan-run · in-progress · — |
| 2026-10-04 | codex/gpt-6.1-sol/xhigh | plan-run · escalated · P09.6 verdict findings:3 (2 major, 1 minor). Packages RED: undeclared Mockery. Read-only scope excludes owning repairs; see artifacts/P09-review/verdict.md.
write-site: pre_mutation: allow · pre_final: block:VALIDATION_RECEIPT_NONZERO |
| 2026-10-04 | codex/gpt-6.1-sol/xhigh | plan-run · in-progress · — |
| 2026-10-04 | codex/gpt-6.1-sol/xhigh | plan-run · closed-green · P09.6 attempt 2 GREEN: a636b1a8 repairs R1-R3 and package gaps; four validation carriers exit 0. Original RED attempt retained. Gitleaks used equivalent read-only launch after hook refusal.
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-04 | codex/gpt-6.1-sol/xhigh | plan-close · in-progress · Checking phase-close admission. |
| 2026-10-04 | codex/gpt-6.1-sol/xhigh | plan-close · closed-green · P09 GREEN from current item acceptance; required closure carrier for P09.6 finalize. Owner scope stops before P10. |
| 2026-10-04 | claude-code/claude-opus-5-5/high | plan-design · no-op · Design finalized; execution has not started. |
| 2026-10-04 | codex | plan-run · in-progress · — |
| 2026-10-04 | codex | plan-run · closed-green · P10.1 GREEN: CE, typed actors, 20 families. Whole-work Grok 4.7/high: 5 findings repaired. Validation GREEN. Completion: artifacts/P10.1-validation/completion.md
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-04 | codex | plan-run · in-progress · — |
| 2026-10-04 | codex | plan-run · closed-green · P10.2 GREEN: implementation, all declared validation, owner-requested whole-item Grok 4.7/high review and disposition. artifacts/P10.2-validation/completion.md
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-04 | codex | plan-run · in-progress · — |
| 2026-10-04 | codex | plan-run · closed-green · P10.3 GREEN: implementation, all declared validation, owner-requested whole-item Grok 4.7/high review and disposition. artifacts/P10.3-validation/completion.md
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-04 | codex | plan-run · in-progress · — |
| 2026-10-04 | codex | plan-run · escalated · Checked implementation and all reported findings corrected. Two completed Grok reviews exhausted the current acceptance budget; owner clarified a different cadence. No GREEN fabricated or review requirement waived. Checkpoint: artifacts/P10.4-validation/checkpoint.md |
| 2026-10-04 | codex | plan-run · in-progress · — |
| 2026-10-04 | codex | plan-run · closed-green · P10.4 accepted under D22: all Grok findings corrected, affected checks GREEN. No independent GREEN claimed. artifacts/P10.4-validation/checkpoint.md
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-04 | codex | plan-run · in-progress · — |
| 2026-10-04 | codex | plan-run · escalated · Implementation and all four Validation groups GREEN; 330 tests. Grok has no complete verdict after timeout and max-turns attempts; review transport exhausted; owner decision pending. |
| 2026-10-04 | codex | plan-run · in-progress · — |
| 2026-10-04 | codex | plan-run · closed-green · CE clients and strict gates validated; requested Grok audit completed with one major finding, repaired with 232 SDK tests and affected PHP checks; implementation closed under D22, no independent GREEN claimed. |
| 2026-10-05 | codex | plan-run · in-progress · — |
| 2026-10-05 | codex | plan-run · closed-green · P10.6 checks GREEN; full candidate-bound validation. Owner explicitly withdrew independent review. Completion Notes and exact reconciliation exceptions: artifacts/P10.6/completion.md. |
| 2026-10-05 | codex | plan-run · no-op · Recorded qualified boundary codes from artifacts/P10.5/close-contract-check.json.
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-05 | codex | plan-run · no-op · Recorded qualified boundary codes from artifacts/P10.6/qualification.json.
write-site: pre_mutation: allow · pre_final: allow |
| 2026-10-05 | codex | plan-run · in-progress · — |
| 2026-10-05 | codex | plan-run · closed-green · P10.7 GREEN under D25: R1 fixed; seven affected checks passed, including HTTP regression in both debug modes. Original Grok FINDINGS retained; no new audit. Details: artifacts/P10-review/verdict.md.
write-site: pre_mutation: allow · pre_final: allow |

## Owner Gates

- —
