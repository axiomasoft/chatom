# Индекс плана — 2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION

**Обновлён:** 2026-09-22

## Карта директорий

| Путь | Назначение |
|:--|:--|
| `plan.md` | stable core: identity, context, rules, routing and contracts |
| `status.md` | generated status projection |
| `phases/P00/P00.md` | detailed P00 context and item index |
| `phases/P00/P00.*.md` | stable P00 item specifications |
| `phases/P01/P01.md` | detailed P01 product-canon context and item index |
| `phases/P01/P01.*.md` | stable P01 research/semantics item specifications |
| `phases/P02/P02.md` | detailed P02 evidence-infrastructure context and item index |
| `phases/P02/P02.*.md` | stable P02 consumer/harness/regression/contract-gate specifications |
| `phases/P03/P03.md` | detailed P03 runtime-context/configuration/isolation context and item index |
| `phases/P03/P03.*.md` | stable P03 definition/context/storage/scope/capability specifications |
| `phases/P04/P04.md` | detailed P04 atomic-command/idempotency context and item index |
| `phases/P04/P04.*.md` | stable P04 receipt/send/extension/replay lifecycle specifications |
| `phases/P05/P05.md` | detailed P05 concurrency/transition/read-state context and item index |
| `phases/P05/P05.*.md` | stable P05 transition/order/projection specifications |
| `phases/P06/P06.md` | detailed P06 delivery/recovery context and item index |
| `phases/P06/P06.*.md` | stable P06 relay/security/recovery specifications |
| `phases/P07/P07.md` | detailed P07 PHP/HTTP/event/client contract context and item index |
| `phases/P07/P07.*.md` | stable P07 contract/toolchain/server/wire/client specifications |
| `phases/P08/P08.md` | detailed P08 companion/data/content lifecycle context and item index |
| `phases/P08/P08.*.md` | stable P08 lifecycle/forum-poll/content-media specifications |
| `phases/P09/P09.md` | detailed P09 package/evolution context and item index |
| `phases/P09/P09.*.md` | stable P09 package/naming/pilot specifications |
| `phases/P10/P10.md` | detailed P10 performance/operations context and item index |
| `phases/P10/P10.*.md` | stable P10 measurement/diagnostics/repair specifications |
| `phases/P11/P11.md`, `phases/P12/P12.md` | detailed developer-experience and release-readiness contexts |
| `phases/P11/P11.*.md`, `phases/P12/P12.*.md` | stable consumer/docs and release-qualification item specifications |
| `bundles/` | generated ordered executor inputs; only currently resolvable items materialize |
| `decisions/` | append-only v2 decisions and generated current/archive/index views |
| `handoff.md` | rolling semantic Next pointer |
| `roadmap.md` | design/execution grouping; never overrides Routing or lifecycle gates |
| `session-routing.md` | exact session groups, model choices and independent audit gates |
| `execution-blueprints.md` | phase-specific implementation shapes and negative proof scenarios |
| `journal.jsonl` | append-only Task lifecycle history |
| `brief/` | durable owner request and sequencing authority |
| `findings/P00/` | future P00 execution evidence plus design continuity carrier |
| `research/` | preserved external research and provenance |
| `foundation.md` | F01–F14 and UX01–UX07 product constraints |
| `coverage.md` | CH/A/N traceability baseline |
| `decisions.md` | preserved pre-v2 D01–D18 design defaults |
| `evidence/` | source-level corrections and validation of the original foundation |
| `open-questions.md` | unresolved evidence questions and defaults |

## Провенанс

| Источник | Слой | Питает | Суть |
|:--|:--|:--|:--|
| `audits/2026-09-22-audit.md` | external repository input | P00–P12 | Initial architecture/API/security findings; hypotheses require revalidation. |
| `foundation.md` | stable design | P00–P12 | Mandatory F01–F14 invariants and UX01–UX07 scenarios. |
| `coverage.md` | stable design | P00, then all owning phases | CH/A/N ownership and required evidence. |
| `evidence/code-findings.md` | findings | P00, P02–P09 | C01–C08 corrections and N01–N11 static findings. |
| `research/sources.md` | research | P00–P12 by topic | Primary-source registry; version-sensitive facts must be refreshed when used. |
| `findings/P00/*` | findings | P01, P02 and later named consumers | Commit-bound product/release/support/public-surface baseline produced by P00 execution. |
| `findings/P01/*` | findings | P02–P08, P11 | Future product canon, scenario and downstream contracts produced by P01 execution. |
| `findings/P02/*` | findings | P03–P07, P09, P12 | Future support, harness, regression, public-contract and gate receipts produced by P02 execution. |
| `findings/P03/*` | findings | P04–P12 | Future compiled runtime/context/storage/scope/capability contract produced by P03 execution. |
| `findings/P04/*` | findings | P05–P08, P10, P12 | Future receipt, atomic-command, replay and retention evidence produced by P04 execution. |
| `findings/P05/*` | findings | P06–P08, P10, P12 | Future transition, ordering, revision and read-state contract produced by P05 execution. |
| `findings/P06/*` | findings | P07, P09, P10, P12 | Future delivery, endpoint-security and authoritative-recovery contract produced by P06 execution. |
| `findings/P07/*` | findings | P08–P12 | Future PHP/HTTP/event/client contract and compatibility evidence produced by P07 execution. |
| `findings/P08/*` | findings | P09–P12 | Future companion lifecycle, forum/poll integrity and content/media evidence produced by P08 execution. |
| `findings/P09/*` | findings | P10–P12 | Future package/evolution/artifact evidence produced by P09 execution. |
| `findings/P10/*` | findings | P11–P12 | Future performance, observability, diagnostics and recovery evidence produced by P10 execution. |
| `findings/P11/*` | findings | P12 | Future packed-consumer, executable-docs and governance evidence produced by P11 execution. |
| `findings/P12/*` | findings | release approval/plan close | Future candidate manifest, qualification evidence, residual risks and readiness verdict produced by P12 execution. |

## Ключевые артефакты `root/`

The plan has no `root/` contract yet. P01 keeps its canon in row-addressable findings; a later phase
may promote a durable contract only when it assigns one fact owner and declared consumers.
