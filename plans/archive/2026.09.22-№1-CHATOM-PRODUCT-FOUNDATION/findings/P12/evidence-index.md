# P12 evidence index

| ID | Status | File | What it proves |
|:--|:--|:--|:--|
| AUDIT | green | `closure-audit.md` | Post-close findings were repaired and all affected gates were rerun |
| CAND-050 | green | `candidate-manifest.md`, `SHA256SUMS` | Frozen `0.5.0` archives plus source/listing identity |
| ART-PACK | green | `artifact-compatibility-evidence.md` | Packed PHP/npm installs and exports |
| UX07 | green | `upgrade-recovery-evidence.md` | Forward `0.1.0` → `0.5.0`; mixed version rejected |
| F12 | green | `behavioral-gate-evidence.md` | Security suite and PostgreSQL membership outcomes |
| UX06 | green | `operations-recovery-evidence.md` | Packed doctor, repair, redrive, and restore behavior |
| F13 | green | `behavioral-gate-evidence.md` | Recorded query/load budgets; workload unchanged |
| F14-DOCS | green | `behavioral-gate-evidence.md` | Claim gate executes against P12 `0.5.0` receipts |
| VERDICT | qualified | `release-readiness.md` | All mandatory P12 gates green; no tag or publish authorization |
| RISKS | no pending material risk | `residual-risk-ledger.md` | Resolved exceptions and accepted absent SBOM |
| NOTES | written | `CHANGELOG.md`, `UPGRADING.md` | `0.5.0` notes and operator order |

P00 has no `evidence-index.md` or `downstream-contract.md` in this plan. P01–P11 indexes and downstream contracts are the terminal inputs named on `phases/P12/P12.4.md`.
