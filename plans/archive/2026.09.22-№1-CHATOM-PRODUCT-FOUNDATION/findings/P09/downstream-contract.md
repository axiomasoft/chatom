# P09 downstream structure contract

Current handoff from P09 to P10–P12, verified in the 2026-09-25 worktree. See `evidence-index.md`, D24 and [`A06`](../execution-audits/A06.md) for the named evidence. Compatibility mode is `migration/deprecation`.

| ID | Guarantee | Rerun trigger |
|:--|:--|:--|
| PKG-ENGINE / PKG-FULL | `axioma-studio/chatom` is the engine; `axioma-studio/chatom-full` requires engine, delivery, attachments and presence. Search/push are optional | Composer graph change |
| PKG-COMPANIONS / EDGE-* | Delivery, attachments, presence, search, push, forum, poll and voice install from packed archives with declared edges; voice requires attachments | Manifest/provider change |
| TBL-* / MIG-EXTRACT | Each package owns its tables. Moved published migrations retain filenames and SQL, so an upgraded app skips already recorded migrations | Migration or ownership change |
| API-* / NAME-* | Public caller names and retained data spellings remain. Reactions uses real subclass bridges, not `class_alias` | Public symbol or naming change |
| CORE-ABSENCE | Engine-only boot exposes no absent companion routes/jobs/tables; null/in-memory defaults are safe | Engine service/provider change |
| ARTIFACT-MATRIX | 15 fresh packed consumer cells pass with PHP 8.3/Laravel 11–12 and PHP 8.4/Laravel 13 on declared SQLite/PostgreSQL profiles | Any packaged file or runner change |
| UPGRADE-MATRIX | Populated packed extraction upgrades preserve attachment/outbox rows; SQLite lower and upper Laravel profiles, PostgreSQL upper profile and `uuid7`/`ulid`/`bigint` upper ID strategies have named runs | Migration or legacy-compatibility change |
| ARCH-GATES | L1 core→companion, L3 internal-core import, L4 foreign-table write, resource I/O and provider-registration negatives are caught by mutation fixtures | Boundary/allowlist change |

P10 may use the table-owner map and tested PostgreSQL transition behavior. Query plans, operational repair tooling and production monitoring remain P10 concerns. P11 may use the corrected install names, naming-retain note and ADR-0003/0004; the historical-comment sweep and a reference consumer remain P11 tasks. P12 may use local artifact hashes and packed upgrade traces, then perform publication, tags and split-repository checks before release.

Do not infer that HEAD alone contains the uncommitted extraction, that local archives are published packages, or that a green root suite replaces a missing packed row. Fresh install and populated upgrade have separate evidence. No `down()` is promised for the extraction move; recovery uses the retained migration identity and backup/forward repair where necessary. A22 has risk-based coverage of every declared ID strategy and supported database seams, not every Cartesian feature combination.
