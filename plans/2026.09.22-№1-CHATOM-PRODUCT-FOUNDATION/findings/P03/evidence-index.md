# P03 evidence index

Authoritative index of P03 deliverables and validation carriers. Bindings name
commit-era HEAD at reconciliation time; rerun affected tests after any change
to compiled definitions, operation context, storage routing, authorization, or
capability posture.

| Item | Artifact | Obligations | Proof |
|:--|:--|:--|:--|
| P03.1 | `findings/P03/compiled-definitions.md` | D05, D06, CH-205, CH-206, REG-CH-006 | `tests/Unit/ConfigurationCompilerTest.php` |
| P03.2 | `findings/P03/operation-pipeline.md` | D07, CH-001, CH-004, REG-CH-001, REG-CH-004 | `tests/Feature/MessageOperationContextTest.php`, `tests/Feature/PanelPipelineOverrideTest.php` |
| P03.3 | `findings/P03/storage-isolation.md` | D06, CH-005, CH-006, A21, REG-CH-005 | `tests/Feature/PanelConnectionIsolationTest.php`, `tests/Feature/Evidence/PanelTransactionConnectionTest.php` |
| P03.4 | `findings/P03/authorization-scope.md` | D07, A08, A20, UX03 | `tests/Feature/PanelScopeBoundaryTest.php`, `tests/Feature/PanelWorkerRehydrationTest.php`, `tests/Unit/PanelPolicyResolverTest.php` |
| P03.5 | `findings/P03/capability-diagnostics.md` | N11, CH-104, CH-301 (contract), F02, F11, UX01 | `tests/Feature/CoreOnlyCapabilityTest.php`, `tests/Feature/OptionalCapabilityMatrixTest.php` |
| P03.6 | `findings/P03/downstream-contract.md` | P04–P12 consumer map | This index + downstream rows |

## Coverage dispositions (selected)

| ID | Disposition | Owner evidence |
|:--|:--|:--|
| CH-001 | green (P03.2) | operation-pipeline + nested send tests |
| CH-004 | green (P03.2) | mandatory stage enforcement |
| CH-005 | green (P03.3) | named connection transaction |
| CH-006 | green (P03.1 compile + P03.3 runtime) | storage-isolation |
| CH-205 | green (P03.1) | unknown core key fail-closed |
| CH-206 | green (P03.1) | config-cache digest stability |
| A08 | green (P03.4) | HTTP/PHP policy parity matrix |
| A20 | green (P03.4) | scope rehydration + stale digest |
| A21 | green (P03.3) | connection-scoped writes |
| N11 | green (P03.5) | core-only history without attachment query |
| F01 | supported via compile freeze | compiled-definitions |
| F02 | partial runtime (optional tables) | capability-diagnostics |
| F04 | supported dedicated/alias only | storage-isolation |
| F11 | compile lockstep | compiled-definitions + capability digest |
| UX03 | green (P03.4) | unknown panel fail-closed |
| UX05 | green (P03.4) | foreign object non-disclosure |

## Freshness

Re-run the proof column when any of these change: `config/chatom.php`, panel
providers, `ConfigurationCompiler`, `OperationContext`/`SendContext`,
`PanelTransaction`, `ScopeResolver`/`ScopeIdentity`, `CapabilityCompiler`, or
panel policy maps. Bookkeeping-only plan edits do not invalidate product tests.

## Must not infer

- Table prefix alone does not isolate; connection + fingerprint does (D06).
- Panel policy class presence does not prove HTTP/PHP parity (P03.4 tests both).
- Boot without a companion package does not prove optional tables are absent-safe
  unless capability posture says so (P03.5).
- After-commit callbacks are not durable delivery (P06 owns recovery).
