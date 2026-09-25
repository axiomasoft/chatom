# 2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION — План №1 — Product foundation Chatom

## 0. Meta

| Поле | Значение |
|:--|:--|
| Plan ID | 2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION |
| Legacy foundation ID | CHATOM-PRODUCT-FOUNDATION-2026-09-22 |
| Short ID | PLAN1 |
| Title | План №1 — Product foundation Chatom |
| Layout | v2 |
| Document Type | Executable Master Plan |
| Authoring Model | gpt-5.6-sol/high (provider-attested, `codex-turn-context-v1`, 2026-09-22) |
| Authoring Toolchain | Swissknifeman `v0.24.1`; stale `0.21.x` cache/runtime prohibited by owner |
| Repository | chatom |
| Related Packages | `axioma-studio/chatom`, `chatom/forum`, `chatom/poll`, `chatom/voice`, `@chatom/*`; root CI/docs/tooling |
| Execution Mode | design-all P00–P12 → independent whole-plan design audit → execute; no item is runnable before a GREEN design-audit receipt |
| Target Operator Classes | implementation/high for bounded evidence or implementation; frontier/high for product semantics, security, compatibility and whole-plan audit |
| Exact execution models and audit schedule | `session-routing.md` (current statuses still come from generated item state) |
| Approval Owner | repository owner |
| Home | repo:chatom |
| visibility | private |
| supersedes | — |
| Paused By | — |

<!-- migration-version: 0.3.0 -->

## 1. Context

Chatom is an embeddable self-hosted Laravel communication engine spanning a compact core,
optional PHP companions and TypeScript clients. This programme turns the 2026-09-22 audit and
the existing API-freeze work into verified product guarantees: accepted commands survive failure,
retries preserve intent, isolation and authorization hold across every entry point, clients
converge after missed events, companions use declared seams, and upgrades have an evidenced path.

The stable product constraints are `foundation.md` (F01–F14, UX01–UX07), the audit mapping is
`coverage.md`, source-level corrections and hypotheses are in `evidence/code-findings.md`, and
the pre-v2 design defaults remain in `decisions.md`. These carriers are inputs, not proof that
runtime behaviour or external adoption has already been verified.

The release target of this plan is a **pre-1.0 `0.5.x` candidate** (initial target `0.5.0`,
with the exact patch version fixed in P12.1 against the real package history), not `1.0.0` or a
claim that the product is fully polished. P12 may recommend publishing that candidate only after
its gates pass; a failed gate leaves the candidate unqualified. Qualification alone does not
authorize publication. Further product refinement and any decision to pursue `1.0.0` belong to
later plans with their own scope and evidence.

The owner-mandated lifecycle is: detail P00–P12 one phase at a time; perform one independent
whole-plan design audit and repair blocking findings; only then begin execution. P00–P12 are
detailed, DA-01–DA-06 are repaired, and the bounded changed-risk recheck is GREEN. The first
execution successor was P00.1 after that candidate became the durable baseline; P00.1–P00.3
have since closed, and the current successor is P00.4 according to generated state.

## 2. Execution Rules

- Repository evidence is fixed to the exact commit recorded by the executing item; drift from the
  original analysis commit `00302acc3f5f19472789d2eaec13101b48d28e87` is classified, not hidden.
- Until P00–P12 are detailed and a separate whole-plan design audit is GREEN, execution of every
  item is lifecycle-gated even when its item contract and bundle are otherwise ready.
- `foundation.md`, `coverage.md`, `decisions.md`, `evidence/code-findings.md` and the source audit
  are preserved as normative design inputs; a later item may supersede a claim only with named
  evidence and downstream impact.
- Repository-grounded claims use `RAG:—`; verified external claims use `RAG:✅`; unavailable or
  inconclusive external facts remain `[UNVERIFIED]` and never prove absence of consumers.
- Static source inspection, a test name and a historical `Done` status are not runtime proof.
  Hypotheses remain hypotheses until the owning phase produces the declared reproducer.
- Public contracts, wire formats, migrations, package dependencies and exported client APIs are
  SemVer surfaces. Compatibility mode is conservative when release or consumer evidence is absent.
- P00 is evidence-only: it may write plan-owned findings and generated lifecycle carriers, but not
  runtime, tests, manifests, migrations, dependencies, release state or external systems.
- One item closes only from its declared Validation carriers. Generated item state, status,
  decisions views, bundles and journal are updated through Task tooling, never by hand.
- Canonical statuses are `⬜ Not started`, `🟡 In progress`, `🟢 Done`,
  `🟠 Done with deviations`, `🔴 Blocked`, `⛔ Skipped by decision`.
- A missing external signal is recorded as unknown with search scope, time and limitation; no
  local tag list, registry miss or inaccessible private telemetry is promoted to “no users”.
- A genuine product choice not determined by owner intent becomes one concrete decision question
  with a recommended default. Routine evidence classification and implementation choices proceed.
- After each design invocation, reconcile stable carriers, generated views, the runnable bundle,
  handoff and delivery receipt. After each future execution item, use the normal v2 closure loop.
- Every executor reads the matching section of `execution-blueprints.md` through its phase context;
  the examples are implementation guidance, while accepted D-records and item Validation govern.
- `session-routing.md` names exact models, grouped sessions and independent audit gates. Its
  current-status note is advisory; generated item state decides what remains runnable.
- The next group after a scheduled audit reads its `findings/execution-audits/Axx.md` receipt.
  An unresolved Major/Blocker in that receipt blocks the dependent group even if item states are
  terminal; routine fixes return to the owning item and receive a changed-risk recheck.

## 3. Routing

Routing covers every detailed item. These routes do not override the lifecycle gate requiring
complete design plus a GREEN whole-plan audit before execution.
The class/effort column below is the original risk class; exact model and session grouping now live
in `session-routing.md`. A session may close several items sequentially without merging their
individual lifecycle records, validation or review requirements.

| Batch | Items | Model class/effort | Exec | Review | Почему |
|:--|:--|:--|:--|:--|:--|
| B00-REPO | P00.1 | implementation/high | plan-exec | light | recommended: bounded repository/package/support inventory with shared manifest, CI and history context. |
| B00-REPO | P00.2 | implementation/high | plan-exec | light | recommended: reuses P00.1 baseline and current docs/tests to classify declared versus actual public surface. |
| solo | P00.3 | frontier/high | plan-run | full | External publication/consumer evidence and SemVer mode are public compatibility inputs; isolation avoids stale registry observations contaminating repository facts. |
| B00-SYNTHESIS | P00.4 | frontier/high | plan-run | full | recommended: broad CH/A/N/C classification reuses the frozen baseline and requires adversarial contradiction checks. |
| B00-SYNTHESIS | P00.5 | frontier/high | plan-run | full | recommended: consumes P00.1–P00.4, resolves cross-carrier contradictions and freezes the downstream evidence contract. |
| B01-CANON | P01.1 | frontier/high | plan-run | full | recommended: bounded Perplexity-assisted discovery plus primary-source verification establishes one evidence ledger for all P01 decisions. |
| B01-CANON | P01.2 | frontier/high | plan-run | full | recommended: reuses the verified ledger and repository vocabulary to settle public product language and domain/capability boundaries. |
| B01-CANON | P01.3 | frontier/high | plan-run | full | recommended: reuses the same identity and trust model to define security-sensitive operation outcomes and replay semantics. |
| B01-CONVERGENCE | P01.4 | frontier/high | plan-run | full | recommended: ordering, recovery, delivery and revocation traces share the operation contract and client/event evidence. |
| B01-CONVERGENCE | P01.5 | frontier/high | plan-run | full | recommended: maps the frozen semantics across public surfaces and UX01–UX07 without reopening the research boundary. |
| B01-CONVERGENCE | P01.6 | frontier/high | plan-run | full | recommended: consumes all P01 artifacts and decision records for one contradiction scan and finite P02–P08 handoff. |
| B02-EVIDENCE | P02.1 | implementation/high | plan-exec | light | recommended: establishes the validated support rows, artifact-only consumer installs and recorded dependency evidence reused by every later P02 gate. |
| B02-EVIDENCE | P02.2 | implementation/high | plan-exec | full | recommended: reuses the resolved environments to build destructive-test guards, independent PostgreSQL sessions and deterministic barrier/crash controls; full review protects against false concurrency proof and unsafe DB targeting. |
| B02-EVIDENCE | P02.3 | implementation/high | plan-exec | full | recommended: consumes the same harness to turn N01–N04 and CH-001–CH-008 into commit-bound reproducers without mixing their later product fixes into P02. |
| B02-GATES | P02.4 | implementation/high | plan-exec | full | recommended: freezes only the P00/P01-approved public surface and shares canonical fixtures across PHP and TypeScript; full review guards against accidentally blessing an incomplete or incidental API. |
| B02-GATES | P02.5 | implementation/high | plan-exec | full | recommended: proves the new gates can fail under bounded negative controls, isolates mutation tooling from the runtime floor and wires a risk-based CI cadence. |
| B02-GATES | P02.6 | implementation/high | plan-exec | full | recommended: reuses all P02 receipts for one contradiction scan and finite P03–P07/P09/P12 downstream evidence contract. |
| B03-RUNTIME | P03.1 | implementation/high | plan-exec | light | recommended: compiles and validates the shared immutable definition snapshot with config-cache and supported-version evidence. |
| B03-RUNTIME | P03.2 | implementation/high | plan-exec | light | recommended: reuses the snapshot to remove ambient operation state and protect mandatory pipeline stages with negative controls. |
| B03-ISOLATION | P03.3 | implementation/high | plan-exec | full | recommended: connection and transaction routing share the P02 database harness; full review guards against cross-panel writes or false atomicity. |
| B03-ISOLATION | P03.4 | implementation/high | plan-exec | full | recommended: reuses the storage/context fixtures to prove authorization, cache, job and event scope; full review protects the disclosure boundary. |
| B03-CLOSE | P03.5 | implementation/high | plan-exec | light | recommended: exercises the capability contract in artifact-only core and full-stack profiles with focused absence controls. |
| B03-CLOSE | P03.6 | implementation/high | plan-exec | light | recommended: reuses all P03 receipts for a bounded contradiction scan and downstream runtime contract. |
| solo | P04.1 | frontier/high | plan-run | full | recommended: the irreversible receipt/schema/retention decision is a manual public-contract boundary before implementation. |
| solo | P04.2 | implementation/high | plan-exec | full | recommended: D19 is produced by a different manual route, so the connection-bound store has an independent implementation launch; full review protects savepoint, constraint and migration correctness. |
| B04-COMMANDS | P04.3 | implementation/high | plan-exec | full | recommended: integrates send fingerprints, children and event intents through one pipeline/transaction context; full review guards against duplicate semantic effects. |
| B04-COMMANDS | P04.4 | implementation/high | plan-exec | full | recommended: reuses the receipt primitive for extension actions and representative companions; full review protects authorization, actor projection and cross-package atomicity claims. |
| B04-LIFECYCLE | P04.5 | implementation/high | plan-exec | full | recommended: binds replay to current authorization and freezes retention/version upgrade behaviour; full review protects privacy and late-retry compatibility. |
| B04-LIFECYCLE | P04.6 | implementation/high | plan-exec | light | recommended: reuses all P04 receipts for a bounded contradiction scan and finite P05–P12 downstream contract. |
| solo | P05.1 | frontier/high | plan-run | full | Product ordering/linearization semantics, primary-source verification and D20 form a public concurrency decision boundary before implementation. |
| B05-CORE | P05.2 | implementation/high | plan-exec | full | recommended: applies D20 with the P02/P03 harness to security-sensitive membership and role races; full review protects roster, owner and authorization invariants. |
| B05-CORE | P05.3 | implementation/high | plan-exec | full | recommended: reuses D20, P04 send outcomes and the same PostgreSQL harness for commit-compatible positions and stale-write prevention; full review protects schema and public ordering claims. |
| B05-VIEWER | P05.4 | implementation/high | plan-exec | full | recommended: reuses membership/order locks to make reaction/pin rows, aggregates and transition facts converge; full review guards silent projection divergence. |
| B05-VIEWER | P05.5 | implementation/high | plan-exec | full | recommended: reuses committed positions and membership visibility for atomic multi-device reads; full review protects private state and false-read disclosure. |
| solo | P05.6 | implementation/high | plan-exec | light | recommended: bounded reconciliation starts only after all P05 implementation groups are terminal and writes only plan evidence. |
| solo | P06.1 | frontier/high | plan-run | full | Delivery scope, crash semantics, endpoint trust, signing and recovery form one security/public guarantee decision boundary that must be frozen before schema or worker changes. |
| B06-RELAY | P06.2 | implementation/high | plan-exec | full | recommended: consumes D21 and the P03–P05 transaction/event contracts to make intent coverage and destination fan-out one recoverable database transition; full review guards against silent loss or cross-scope recipients. |
| B06-RELAY | P06.3 | implementation/high | plan-exec | full | recommended: reuses the same delivery ledger and PostgreSQL harness for fenced leases, retries, DLQ and crash ambiguity; full review guards stale-worker overwrite and false exactly-once claims. |
| B06-BOUNDARIES | P06.4 | implementation/high | plan-exec | full | recommended: reuses immutable delivery identity and endpoint revisions to enforce audience, revocation, signing, secret and SSRF policy; full review protects the external disclosure boundary. |
| B06-BOUNDARIES | P06.5 | implementation/high | plan-exec | full | recommended: reuses D21 event identity/audience and P05 revisions to expose authoritative snapshot recovery without conflating it with history pagination; full review protects stale or revoked client state. |
| solo | P06.6 | implementation/high | plan-exec | light | recommended: bounded reconciliation starts only after all P06 implementation groups are terminal and writes only plan evidence. |
| solo | P07.1 | frontier/high | plan-run | full | Contract ownership, standards/toolchain evidence and SemVer migration form one public compatibility decision boundary before PHP or wire changes. |
| B07-SERVER | P07.2 | implementation/high | plan-exec | full | recommended: applies D22 to the transport-neutral caller/implementer boundary; full review protects named arguments, extension contracts, outcomes and stable failure identity. |
| B07-SERVER | P07.3 | implementation/high | plan-exec | full | recommended: reuses the PHP contract and selected schema toolchain to align routes, resources, errors, limits, cursors and preconditions; full review protects compatibility and package-scoped authorization/error behaviour. |
| B07-WIRE | P07.4 | implementation/high | plan-exec | full | recommended: reuses HTTP resource schemas plus P06 identities/audience/recovery guarantees for versioned event payloads; full review protects viewer privacy and event compatibility. |
| B07-WIRE | P07.5 | implementation/high | plan-exec | full | recommended: consumes the same HTTP/event fixtures and P06 recovery contract to repair N08 and prove client convergence; full review protects public exports and stale/revoked state handling. |
| solo | P07.6 | implementation/high | plan-exec | light | recommended: bounded reconciliation starts only after all P07 implementation groups are terminal and writes only plan evidence. |
| solo | P08.1 | frontier/high | plan-run | full | recommended: companion ownership, compatibility, data lifecycle and external-content trust form one public/security decision boundary before migrations or runtime edits. |
| solo | P08.2 | implementation/high | plan-exec | full | recommended: forward migrations plus real PostgreSQL transition races are an irreversible database boundary isolated from untrusted-media work. |
| solo | P08.3 | implementation/high | plan-exec | full | recommended: hostile document/media bytes, storage crash recovery and browser rendering form a separate external security boundary. |
| solo | P08.4 | implementation/high | plan-exec | light | recommended: bounded reconciliation starts only after P08.1–P08.3 are terminal and writes only plan evidence. |
| solo | P09.1 | frontier/high | plan-run | full | Package identity, public/internal boundaries, naming compatibility and irreversible migration order form one public-contract decision boundary before manifests, namespaces or data move. |
| B09-EVOLUTION | P09.2 | implementation/high | plan-exec | full | recommended: applies D24 to the independently installable artifact graph; full review protects dependency direction, absence safety, provider discovery and migration ownership. |
| B09-EVOLUTION | P09.3 | implementation/high | plan-exec | full | recommended: reuses D24 and the artifact graph for selective public/data renames, populated forward migrations and mixed-version proof; full review protects irreversible compatibility surfaces. |
| B09-EVOLUTION | P09.4 | implementation/high | plan-exec | full | recommended: starts after package and naming surfaces stabilize, limits feature-first movement to Reactions and proves architecture gates fail on representative violations. |
| solo | P09.5 | implementation/high | plan-exec | light | recommended: bounded reconciliation starts only after P09.1–P09.4 are terminal and writes only plan evidence. |
| solo | P10.1 | frontier/high | plan-run | full | recommended: freezes archived-gate dispositions, evidence classes, signal privacy and repair authority before operational implementation. |
| B10-OPERABILITY | P10.2 | implementation/high | plan-exec | full | recommended: builds one reproducible dataset/profile context for query plans, contention, load baselines and budgets. |
| B10-OPERABILITY | P10.3 | implementation/high | plan-exec | full | recommended: applies D25 to bounded telemetry, audit and read-only doctor surfaces; full review protects privacy and stable diagnostics. |
| solo | P10.4 | implementation/high | plan-exec | full | recommended: starts after measurement and diagnostics, then proves scoped repair/redrive under crash/concurrency and reconciles P10 evidence. |
| solo | P11.1 | implementation/high | plan-exec | light | recommended: establishes one bounded executable claim/snippet gate from terminal contracts; light review is sufficient because it adds no product semantics and P12 reuses its evidence. |
| B11-CONSUMERS | P11.2 | implementation/high | plan-exec | light | recommended: reuses the claim gate and P09 archives for the core-only, isolation and public-extension Laravel consumer flows. |
| B11-CONSUMERS | P11.3 | implementation/high | plan-exec | light | recommended: runs independently beside P11.2 against npm tarballs for chat reconnect and forum journeys, with upstream failures returned to their contract owners. |
| solo | P11.4 | implementation/high | plan-exec | light | recommended: starts after both consumer proofs, publishes only evidenced guidance/governance and performs inline P11 reconciliation without an extra review round. |
| solo | P12.1 | implementation/high | plan-exec | light | recommended: freezes one candidate/evidence identity with deterministic invalidation; executable manifest checks and the independent whole-plan design audit make a multi-stage item review redundant. |
| B12-QUALIFY | P12.2 | implementation/high | plan-exec | light | recommended: reuses P02/P07/P09/P11 artifact fixtures for packed-install, public-contract and upgrade qualification; failures return to their owning phase instead of adding review ceremony. |
| B12-QUALIFY | P12.3 | implementation/high | plan-exec | light | recommended: independently reruns only candidate-sensitive security, failure, recovery and measured operational gates with machine-readable results and no product repair authority. |
| solo | P12.4 | implementation/high | plan-exec | light | recommended: starts after both qualification streams and mechanically reconciles their digests, risks and verdict; material exceptions still require explicit owner disposition, not another generic review stage. |

## 5. Decision Log

Accepted v2 decisions live in `decisions/`; generated views are rebuilt with
`python3 <task-package>/scripts/plan-views.py decisions --plan-dir <plan-dir>`.
The existing `decisions.md` remains the preserved pre-v2 registry of D01–D18 design defaults until
their owning phases affirm, refine or supersede them with evidence.

## 7. Contracts

### Consumed

| Контракт | Донор-план | Pinned | Замечено | Реакция |
|:--|:--|:--|:--|:--|
| `plans/archive/2026.07.26-CHATOM-API-FREEZE/brief/01-refinements.md` | legacy `2026.07.26-CHATOM-API-FREEZE` | frozen owner decisions, exact commit to be rechecked in P00 | 2026-09-22 | Preserve until P00 proves drift and an owning phase records supersession. |
