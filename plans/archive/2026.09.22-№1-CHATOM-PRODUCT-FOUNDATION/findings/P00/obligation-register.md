# P00.4 obligation register

Frozen product baseline: `f87659ffcadb869dc8770ea1045f39c535e3c05c` (P00.1/P00.2). Audit commit: `00302acc3f5f19472789d2eaec13101b48d28e87`.
P00.3 consumer observation HEAD: `7f4c6b1213c1f4b02802bd6a4e92ca0bf693fc0c`. Compatibility mode: `migration/deprecation`.
Observed class is static inspection unless noted. No `confirmed-runtime` row: P00 executed no reproducer.

Census: 32 CH + 25 A + 11 N + 8 C = 76 obligation IDs. No ID dropped.

## Guards

- **C01:** CH-303/N05 must not be rewritten as “create PostgreSQL CI”. The `test-postgres` job already exists; remaining proof is real concurrency and matrix truth.
- **C05:** Empty local tags, empty `git ls-remote --tags`, and registry not-found are not proof of zero consumers.
- **C06** next proof is P03.3 connection identity, not a shared-table hunt.
- **C07** next proof is P03.2 context isolation.
- **C08** next proof is P06.1–P06.2 delivery-intent / fan-out semantics.

## Matrix

| ID | Status | Severity | Evidence | Confidence | Primary owner | Supporting | Next proof | F/UX | Notes |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| CH-001 | confirmed-static | P1 | `evidence/code-findings.md` C07; `packages/core` send pipeline uses ambient/container state (audit CH-001) | high | P03 | P01.3/P02.3 → `findings/P02/regression-baseline.md` | P03.2 nested-operation context isolation | F01,F02,UX03 | C07 is the primary correction: request/job `scoped` binding is not enough. |
| CH-002 | hypothesis | P0 | `coverage.md` CH-002; related `N01`/`N03` static paths in PersistMessage/ExtensionActionService | medium | P04 | P01.3/P06 | P04.3 replay does not emit second child/event/delivery intents | F03,F06,UX02 |  |
| CH-003 | hypothesis | P0 | `coverage.md` CH-003; fingerprint/conflict not runtime-proved | medium | P04 | P01.3/P07 | P04.1/P04.3 same-key different-intent conflict | F06 |  |
| CH-004 | hypothesis | P1 | `coverage.md` CH-004; no P00 executed composition rejection | medium | P03 | P02.3 → `findings/P02/regression-baseline.md` | P03.2 mandatory pipeline stages with negative controls | F04 |  |
| CH-005 | hypothesis | P0 | `coverage.md` CH-005; C06/N07 warn global outbox ≠ panel ACID | medium | P03 | P04/P06 | P03.3 named connection on repositories/transactions | F05,UX03 | Connection identity is C06→P03.3, not a shared-table verdict. |
| CH-006 | hypothesis | P1 | `coverage.md` CH-006; C06: missing `where(panel)` ≠ leak under dedicated tables | medium | P03 | P01.2/P07/P08 | P03.3/P03.4 dedicated vs shared vs alias proof | F01,F05,UX03 | Must not invent shared-table tenancy as a new feature. |
| CH-007 | hypothesis | P1 | `coverage.md` CH-007; no P00 membership-race execution | medium | P05 | P02.3 → `findings/P02/regression-baseline.md` | P05.2 concurrent add/remove/rejoin on real PG | F07,UX04 |  |
| CH-008 | confirmed-static | P1 | `evidence/code-findings.md` N04 ReadReceiptService `advanced`=id-differs; controller unknown `up_to`→latest | high | P05 | P01.4/P07 | P05.5 monotonic private read watermark + unknown-target fail | F07,UX02 | Primary defect row is N04; CH-008 keeps the tuple/monotonicity obligation. |
| CH-101 | hypothesis | P2 | `coverage.md` CH-101 | medium | P07 | P03 | P07.3 HTTP 4xx vs PHP domain rules | F03,F09 |  |
| CH-102 | hypothesis | P2 | `coverage.md` CH-102 | medium | P07 | P10 | P07.3 cursor/page bound tests | F07,F10 |  |
| CH-103 | hypothesis | P2 | `coverage.md` CH-103 | medium | P07 | P01.5/P02.4 → `findings/P02/public-contract-baseline.md` | P07.2/P02.4 stable machine error codes | F09,F10 |  |
| CH-104 | hypothesis | P2 | `coverage.md` CH-104 | medium | P07 | P03 | P07.3 package JSON errors scoped | F10 |  |
| CH-105 | hypothesis | P2 | `coverage.md` CH-105 | medium | P07 | P01.5/P06 | P07.4 event envelope vs HTTP/SDK | F08,F09 |  |
| CH-106 | hypothesis | P0 | `coverage.md` CH-106; C08 replaces 'broadcast once' with intent+retry/dedup | medium | P06 | P01.4/P07 | P06.1–P06.2 delivery-intent and fan-out protocol | F05,F08,UX02,UX06 | C08 is the wording correction; do not require exactly-once network delivery. |
| CH-107 | hypothesis | P2 | `coverage.md` CH-107 | medium | P10 | P05 | P10.2 membership query plans | F13 |  |
| CH-108 | hypothesis | P2 | `coverage.md` CH-108 | medium | P05 | P01.4/P07 | P05.3 empty-channel activity vs last message | F07 |  |
| CH-201 | hypothesis | P2 | `coverage.md` CH-201 | medium | P01.2 | P01.6/P11.4 | P01.2 glossary freeze | F09,UX05 |  |
| CH-202 | accepted-decision | P2 | `coverage.md` CH-202; `findings/P00/compatibility-mode.md` migration/deprecation; aliases not unconditional | high | P09 | P01.2 | P09.1 naming/compat under D02+P00.3 mode | F11,F14,UX07 | Compatibility mode forbids treating empty tags as a free rename. |
| CH-203 | hypothesis | P2 | `coverage.md` CH-203 | medium | P08 | P09 | P08.1 accepted_by vs Actor | F09,UX04 |  |
| CH-204 | hypothesis | P2 | `coverage.md` CH-204 | medium | P08 | P01.2/P09 | P08.1 forum Message/Post public language | F11,UX04 |  |
| CH-205 | hypothesis | P2 | `coverage.md` CH-205 | medium | P03 | P01.2 | P03.1 unknown core keys fail-fast | F02 |  |
| CH-206 | hypothesis | P1 | `coverage.md` CH-206 | medium | P03 | P01.2/P02.3 → `findings/P02/regression-baseline.md` | P03.1 freeze/lifecycle/cacheability | F02 |  |
| CH-207 | hypothesis | P2 | `coverage.md` CH-207 | medium | P09 | P08 | P09.2 schema builder ownership | F11 |  |
| CH-208 | documentation-drift | P2 | `evidence/code-findings.md` N09; installation.md claims json()→jsonb; PostgresGrammar typeJson=`json` | high | P08 | P10/P11.4 | P08.1 type decision + docs/schema parity | F11,F14 | Primary row N09. |
| CH-301 | hypothesis | P2 | `coverage.md` CH-301 | medium | P10 | P03 | P10.3 doctor config+schema diagnostics | F13,UX06 |  |
| CH-302 | documentation-drift | P1 | `findings/P00/promise-drift.md` PD-SNAPSHOT; no api-surface.snapshot.php; no composer snapshot script; C02 | high | P02.4 | P07/P12 · `findings/P02/public-contract-baseline.md` | P02.4 real generator/baseline/CI | F10,F14 | C02: spec exists; do not treat the missing gate as absence of SemVer policy. |
| CH-303 | hypothesis | P0 | C01: `.github/workflows/ci.yml` already has `test-postgres` PostgreSQL 16. Remaining work is real concurrency, not a second job. N05 is matrix drift, not 'no Postgres CI'. | high | P02.2/P02.3 | P04–P06 · `findings/P02/harness-receipt.md` | P02.2/P02.3 harness + commit-bound PG races | F05,F14 | GUARD: must not become 'create PostgreSQL CI'. |
| CH-304 | hypothesis | P2 | `coverage.md` CH-304 | medium | P09 | P02.5/P08 · `findings/P02/gate-sensitivity.md` | P09.4 architecture tests fail on violation | F11,UX05 |  |
| CH-305 | hypothesis | P2 | `coverage.md` CH-305 | medium | P10 | P05/P08 | P10.2 query/index measurements | F13 |  |
| CH-306 | hypothesis | P2 | `coverage.md` CH-306 | medium | P10 | P04/P06 | P10.3 metrics/tracing without PII | F12,F13 |  |
| CH-307 | improvement | P3 | `coverage.md` CH-307 | medium | P09 | P11.4 | P09.5 comments→ADR links | F14 |  |
| CH-308 | hypothesis | P3 | `coverage.md` CH-308 | medium | P11.4 | P12 | P11.4 LICENSE/SECURITY/templates | F14,UX01 |  |
| A01 | improvement | P3 | `coverage.md` A01 | medium | P09 | — | P09.4 feature-first pilot without behaviour change | F11,UX05 | Feature-first layout, provider registrars, commands/actions/repositories |
| A02 | hypothesis | P1 | `coverage.md` A02; PD-CORE-SPLIT/C03 code still in core | high | P09 | — | P09.2 Composer artifacts + architecture tests | F11,UX01 | Core/companion dependency direction |
| A03 | hypothesis | P1 | `coverage.md` A03; P00.2 public-surface inventory exists, snapshot gate missing | high | P07 | — | P07.1/P02.4 public baseline classification | F09,F10,F14 | Public baseline всех поверхностей, implementer BC, config defaults |
| A04 | hypothesis | P0 | `coverage.md` A04; N01 unique-violation path | high | P04 | — | P04.2 foreign unique/FK not replay | F06 | Узкая классификация unique violations |
| A05 | hypothesis | P0 | `coverage.md` A05; N07 global outbox | high | P06 | — | P06.2 same-connection vs global outbox contract | F05,F12 | Shared/global outbox vs panel connections |
| A06 | improvement | P2 | `coverage.md` A06 | medium | P10 | — | P10.4 projection repair matrix | F13 | Channel/member/reaction/ranking/last-message projections и repair |
| A07 | improvement | P2 | `coverage.md` A07 | medium | P06 | — | P06.1 unified event creation semantics | F08 | Unified event creation для send/edit/delete/member/read/reaction |
| A08 | hypothesis | P1 | `coverage.md` A08 | medium | P03 | — | P03.4 HTTP/PHP/consumer authorization parity | F01,F12 | Gate и panel policy divergence; reasoned authorization |
| A09 | improvement | P2 | `coverage.md` A09 | medium | P07 | — | P07.3 route conventions; rename only with cause | F10,UX07 | Route conventions и ephemeral typing semantics |
| A10 | hypothesis | P1 | `coverage.md` A10; N04 backward cursor | high | P05 | — | P05.5 optimistic edit vs mark-read | F07 | Optimistic edits и concurrent mark-read |
| A11 | hypothesis | P2 | `coverage.md` A11 | medium | P08 | — | P08.1 forum table map / multi-panel | UX04 | Forum table map/multi-panel, sidecar ownership, slug scope |
| A12 | hypothesis | P2 | `coverage.md` A12 | medium | P08 | — | P08.2 forum constraints/indexes | UX04,F13 | Forum constraints/checks/taxonomy cycles/feed indexes |
| A13 | hypothesis | P2 | `coverage.md` A13 | medium | P08 | — | P08.2 ranking/cursor exact values | F07,UX04 | Floating scores, precise cursors и mutable ranking |
| A14 | improvement | P3 | `coverage.md` A14 | medium | P09 | — | P09.3 selective naming + migration cost | F14,UX07 | Boolean/timestamp/metadata/state naming |
| A15 | improvement | P2 | `coverage.md` A15 | medium | P10 | — | P10.2 batch extension N+1 budgets | F13 | Batch extension/viewer projection и N+1 |
| A16 | hypothesis | P1 | `coverage.md` A16 | medium | P06 | — | P06.4 SSRF/DNS/redirect negative egress | F12 | SSRF webhooks/link cards, DNS/redirects |
| A17 | hypothesis | P1 | `coverage.md` A17 | medium | P08 | — | P08.3 adversarial upload/media | F12,UX04 | MIME/bombs/path/overwrite/ownership, voice resource limits |
| A18 | hypothesis | P1 | `coverage.md` A18 | medium | P06 | — | P06.4 HMAC/replay/redaction | F12 | HMAC secrets/timestamps/replay и private metadata |
| A19 | hypothesis | P1 | `coverage.md` A19 | medium | P08 | — | P08.3 mass-assignment/XSS/content limits | F12 | Mass assignment, morph/source allowlist, XSS, content limits |
| A20 | hypothesis | P1 | `coverage.md` A20 | medium | P03 | — | P03.4 panel selector/cursor/TOCTOU | F01,F12 | Panel selector, cursor tampering, distributed rate limits, TOCTOU |
| A21 | hypothesis | P2 | `coverage.md` A21 | medium | P03 | — | P03.1 SQL identifier/dialect validation | F02 | SQL identifier validation, generated names, schema qualification |
| A22 | hypothesis | P2 | `coverage.md` A22 | medium | P09 | — | P09.3 fresh/upgrade/rollback matrix | F14,UX07 | Fresh/upgrade/rollback, all ID strategies, feature combinations |
| A23 | hypothesis | P2 | `coverage.md` A23 | medium | P02.5 | — | P02.5 gate-sensitivity proof | F14 | Mutation testing и architecture invariants |
| A24 | improvement | P2 | `coverage.md` A24 | medium | P10 | — | P10.3 audit trail without body/secrets | F12,F13 | Audit trail moderation/role/removal/endpoints/repair |
| A25 | hypothesis | P1 | `coverage.md` A25 | medium | P02.3 | — | P02.3 reproducers before redesign | F14 | Safety net до rename, runtime validation hypotheses |
| N01 | confirmed-static | P0 | `evidence/code-findings.md` N01 PersistMessage unique-violation SELECT without savepoint; product @ `f87659f` | high | P04 | — | P04.2 two-session PG barrier, loser ≠ 25P02 | F05,F06 | PostgreSQL aborted transaction/savepoint, write readback |
| N02 | confirmed-static | P0 | `evidence/code-findings.md` N02 OutboxRelay claimPending commits dispatched before fanOut | high | P06 | — | P06.2/P06.3 crash after claim / partial fan-out | F05,F08,UX06 | Crash до/во время fan-out, после queue dispatch |
| N03 | confirmed-static | P0 | `evidence/code-findings.md` N03 ExtensionActionService cache claim before DB::transaction | high | P04 | — | P04.4 exception/retry/crash + viewer replay | F06,F11 | Rollback cache claim, collision scope, viewer replay parity |
| N04 | confirmed-static | P1 | `evidence/code-findings.md` N04 ReadReceiptService/Controller | high | P05 | — | P05.5 reverse-order devices, unknown id, false readBy | F07,UX02 | Старый/чужой/неизвестный target, ложный readBy |
| N05 | confirmed-static | P1 | `evidence/code-findings.md` N05; `findings/P00/package-support-matrix.md` Pest^4 vs PHP 8.2; lock Laravel 13 vs job label 12 | high | P02.1 | — | P02.1 actual support rows; do not 'create PostgreSQL CI' (C01) | F14 | `findings/P02/support-matrix.md`: PHP floor, test tooling и фактический Laravel job version |
| N06 | documentation-drift | P1 | `findings/P00/promise-drift.md` PD-SNAPSHOT, PD-CORE-SPLIT; C02/C03 | high | P00 | — | P09/P11 promised vs implemented vs checked vs consumed table | F01,F11,F14 | Целевые docs против current artifacts; recheck P09/P11 |
| N07 | hypothesis | P1 | `evidence/code-findings.md` N07 OutboxRelay endpoints unfiltered by panel; PanelTablesBuilder names outbox global | medium | P06 | — | P06.1/P03.3 named delivery scope vs global integration | F01,F05,F12 | Trusted global endpoint либо panel-scoped routing |
| N08 | confirmed-static | P1 | `evidence/code-findings.md` N08 clients/client realtime.ts reconcileMessage overwrite | high | P07 | — | P07.5 HTTP/event inversion + reconnect | F08,F09,UX02 | Поздний thin event не стирает HTTP state; replay/reconnect |
| N09 | documentation-drift | P2 | `evidence/code-findings.md` N09 installation.md vs PostgresGrammar::typeJson | high | P08 | — | P08.1 docs/schema type decision | F11,F14 | JSON grammar/schema/docs parity |
| N10 | hypothesis | P2 | `evidence/code-findings.md` N10 (created_at,id) is not commit order; not a confirmed runtime bug | medium | P05 | — | P01.4/P05.1 history vs read vs delivery axes | F07,F08 | Late commit не спрятан обещанием stable tuple |
| N11 | confirmed-static | P1 | `evidence/code-findings.md` N11 getHistory always with('attachments'); table optional | high | P03 | — | P03.5 core-only nonempty history without attachment table | F02,F11,UX01 | Nonempty core-only history без attachment table |
| C01 | confirmed-static | P1 | `evidence/code-findings.md` C01; `findings/P00/package-support-matrix.md` `ci.test-postgres` Postgres 16. Job existence ≠ successful run. | high | P02 | P04–P06 | P02.2/P02.3 extend the existing job with real concurrency; never 'create PostgreSQL CI' | F14 | GUARD |
| C02 | confirmed-static | P2 | `evidence/code-findings.md` C02; docs/reference/semver-policy.md and api-snapshot.md exist; PD-SNAPSHOT shows generator/CI missing | high | P02.4 | P07/P12 | P02.4 distinguish spec vs generator vs baseline vs CI | F10,F14 |  |
| C03 | confirmed-static | P2 | `evidence/code-findings.md` C03; docs/architecture/core-boundary.md vs packages/core still shipping webhooks/attachments/presence | high | P09 | P00/P11 | P09.1/P09.2 accepted architecture vs current core bytes | F11,F14 |  |
| C04 | accepted-decision | P2 | `evidence/code-findings.md` C04; `findings/P00/package-support-matrix.md` db-mysql unsupported/unknown; installation PostgreSQL-first + SQLite | high | P02.1 | P00.3 | P02.1 keep MySQL out of support until an evidenced row exists | F14 |  |
| C05 | accepted-decision | P1 | `evidence/code-findings.md` C05; `findings/P00/compatibility-mode.md` migration/deprecation; empty local/remote tags are not zero consumers; private consumers unknown | high | P00.3 | P01/P07/P09/P11/P12 | P01/P07/P09/P11/P12 consume migration/deprecation; never infer zero users from empty tags | F14,UX07 | GUARD |
| C06 | confirmed-static | P1 | `evidence/code-findings.md` C06 dedicated tables vs shared-table tenancy | high | P03.3 | P03.4/P06 | P03.3 connection-identity proof (named panel connection); not a `where(panel)` hunt on dedicated tables | F01,F05,UX03 | P03.3 |
| C07 | confirmed-static | P1 | `evidence/code-findings.md` C07 scoped binding is request/job lifecycle only | high | P03.2 | P03.1 | P03.2 explicit OperationContext through nested send | F01,F02 | P03.2 |
| C08 | confirmed-static | P1 | `evidence/code-findings.md` C08 one domain transition ≠ one network delivery | high | P06.1 | P06.2 | P06.1–P06.2 delivery-intent + documented retry/dedup; not exactly-once fan-out | F05,F08,UX06 | P06.1-P06.2 |
