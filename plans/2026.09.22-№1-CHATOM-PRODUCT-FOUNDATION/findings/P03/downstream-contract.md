# P03 downstream runtime contract

Finite guarantees and limits for P04–P12. Row owners link to findings; this file
states what downstream phases may rely on and what they must not infer.

Change control: new product meaning requires a decision and a delta row here.

## CFG — compiled definitions (P03.1)

| Row | Status | May rely on | Must not infer |
|:--|:--|:--|:--|
| CFG-001 | green | Single compile path `ConfigurationCompiler::compile`; frozen `RuntimeDefinitions` singleton; digest stable under JSON round-trip | Live `config()` mutations change an already-resolved snapshot |
| CFG-002 | green | Closed core keys; namespaced vendor keys ignored by core compiler | Unknown core keys are silently accepted |
| CFG-003 | green | Storage fingerprint includes connection + core tables; alias explicit | Shared tables on one connection are supported tenancy |

**Freshness:** re-validate `ConfigurationCompilerTest` after config schema edits.

## CTX — operation context (P03.2)

| Row | Status | May rely on | Must not infer |
|:--|:--|:--|:--|
| CTX-001 | green | Per-send `OperationContext` injected into pipes; not container-scoped | Nested send shares outer mutable state |
| CTX-002 | green | Mandatory pipes ValidateContent → AuthorizeSender → PersistMessage enforced before transaction | Panel override may drop ValidateContent |

**Freshness:** pipeline composition tests on any `SendMessagePipeline` change.

## STORE — storage isolation (P03.3)

| Row | Status | May rely on | Must not infer |
|:--|:--|:--|:--|
| STORE-001 | green | Panel work uses `PanelTransaction` on `panel.connectionName()` | `database.default` scopes panel writes |
| STORE-002 | green | Repositories fail closed on mixed-connection models | Model class choice alone picks connection |
| STORE-003 | green | Overlapping ids on distinct connections stay isolated | Prefix without connection isolates |

**Freshness:** connection isolation feature tests after schema or model connection changes.

## SCOPE — authorization and scope (P03.4)

| Row | Status | May rely on | Must not infer |
|:--|:--|:--|:--|
| SCOPE-001 | green | `ScopeResolver` fail-closed unknown panels; HTTP/PHP use `PanelPolicyResolver` | Unknown selector falls back to default panel rows |
| SCOPE-002 | green | Cache/rate/typing keys include definition digest + panel | Channel id alone scopes cache |
| SCOPE-003 | green | Jobs carry `ScopeIdentity`; stale digest fails closed | Worker inherits request scope |

**Freshness:** scope boundary tests after policy or cache key changes.

## CAP — optional capabilities (P03.5)

| Row | Status | May rely on | Must not infer |
|:--|:--|:--|:--|
| CAP-001 | green | `CapabilityRegistry` per panel from compile; read paths gate optional relations | `featureEnabled()` at runtime replaces compiled posture |
| CAP-002 | green | Disabled/absent optional slots issue no optional-table queries on read | Missing table errors are acceptable on read |
| CAP-003 | green | Writes with attachments when disabled fail closed (`attachments_disabled`) | Upload route alone enforces absence |
| CAP-004 | contract | `ConfigurationDiagnostics` CAP-* codes without I/O | Doctor UI exists in core (P10.3) |
| CAP-005 | green | Unknown extension node on read keeps snapshot; unregistered write still rejected | Resolver queries child tables when extensions disabled |

**Freshness:** `CoreOnlyCapabilityTest` + matrix tests after capability or repository changes.

## Decisions D05–D07 alignment

| Decision | P03 receipt |
|:--|:--|
| D05 | Immutable compiled definitions + capability digest |
| D06 | Dedicated/alias storage; connection in fingerprint |
| D07 | Explicit operation context + job reauthorization |

## Consumer map (P04–P12)

| Phase | Consume | Do not re-prove in P03 |
|:--|:--|:--|
| P04 | CTX-*, STORE-001, SCOPE-001 | Idempotency receipt (P04) |
| P05 | SCOPE-*, STORE-* | Read cursor semantics (P05) |
| P06 | STORE-001, global outbox limits | Outbox relay recovery (P06) |
| P07 | SCOPE-*, CAP read gates | Wire envelope (P07) |
| P08 | CAP-005 extension read/write | Companion domain rules |
| P09 | CFG-*, CAP-* | Package extraction moves |
| P10 | CAP-004 diagnostics contract | Doctor command UI |
| P11 | CFG digest + client contracts | TS merge behaviour (N08) |
| P12 | evidence-index freshness rules | Whole-plan audit closure |

## Contradictions

No unresolved product contradictions among P03.1–P03.5 receipts at index time.
Shared-table tenancy remains explicitly unsupported (P01/P03 scope exclusion).
