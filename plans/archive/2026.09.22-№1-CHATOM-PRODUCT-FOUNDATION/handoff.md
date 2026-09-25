# HANDOFF — 2026-09-25 — after P12

**Next:** terminal: план закрыт

| Параметр | Значение |
|:--|:--|
| Batch | n/a |
| Context | scope-complete |
| Суть | План №1 терминален; каталог перенесён в `plans/archive/`; `plans/ACTIVE.md` сброшен. |

**Done:** все 13 фаз и 68 items в статусе 🟢 Done; post-close audit P12 и candidate `0.5.0` квалифицированы для закрытия плана. Архивирование: `plans/2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION` → `plans/archive/2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION`; обновлены machine paths в P12/docs gates и regression baseline.

**Remaining:** вне протокола — tag, publish и deploy по решению владельца. Любое изменение source или frozen artifacts требует перезапуска qualification map из `findings/P12/qualification-map.md`.

**Sources of truth:** `findings/P12/closure-audit.md`; `findings/P12/release-readiness.md`; `docs/reference/release-truth.md`; `CHANGELOG.md`; `UPGRADING.md`.

**Open risks:** нет блокеров plan-closure. SBOM и attestation остаются accepted absent capability для локального candidate (см. residual-risk-ledger).

**Workarounds/Deferred/Open questions:**
- workarounds: —
- deferred: post-1.0 polish и отдельные product plans вне scope PLAN1
- open_questions: —

## Migration checklist (`plan-close archive`, 2026-09-25)

Каталог `root/` в этом layout v2 плане отсутствовал. Consumer-facing материал уже в репозитории через исполнение P07/P11/P12:

| Источник (план) | Назначение (repo) | Статус |
|:--|:--|:--|
| P07 public contract index | `docs/reference/*`, API/client snapshots | migrated during execution |
| P11 documentation contract | `tests/Consumers/Docs/`, `scripts/docs-claim-gate.php` | migrated during execution |
| P12 release / upgrade narrative | `CHANGELOG.md`, `UPGRADING.md`, `docs/reference/release-truth.md` | migrated during execution |
| `foundation.md`, `coverage.md`, `decisions/`, `findings/` | — | archive-only plan evidence |
| Frozen `dist/p12.1/` candidate bytes | `dist/p12.1/` at repo root | outside plan tree; P12.1 identity unchanged |

Остались только в архиве (не consumer-docs): design audit registers, phase evidence ledgers, research queries, session bundles under `bundles/` and `.plan-cache/`.

RU locale (`docs/ru/`) не трогали — вне скоупа этой архивации.
