# P09 evidence index

Current worktree verification, 2026-09-25. This replaces the pre-A06 snapshot of missing packed cells. Evidence is bound to the uncommitted extraction worktree and named local runs, not to HEAD alone. Compatibility mode remains `migration/deprecation`. D24 is the accepted package/naming decision; [`A06`](../execution-audits/A06.md) records the independent audit and fixes.

| Carrier | Result | Direct evidence and boundary |
|:--|:--|:--|
| P09.1 PKG-*, EDGE-*, TBL-*, API-*, NAME-* | green | D24, `package-evolution-contract.md`, `public-internal-map.md`, `naming-migration-matrix.md`; engine remains `axioma-studio/chatom`, batteries is `axioma-studio/chatom-full` |
| P09.2 dependency graph and absence | green | all PHP package manifests, `PackageGraphTest`, `CoreOnlyBootTest`; core uses public extension/sink contracts and boots without companion routes/jobs/tables |
| P09.2 packed fresh installs | green on declared 15-row matrix | `scripts/test-consumer-install.sh`, `tests/Consumer/matrix.json`, `tests/Consumer/receipts/`; two PHP 8.3 lower rows plus 13 PHP 8.4 rows, including PostgreSQL core, every extracted companion, forum+poll, voice+attachments and batteries |
| P09.2 provider/config/migrate/smoke | green | every packed row uses a fresh Laravel app, package discovery, `config:cache`, migration and a minimal scenario; runner checks actual CLI PHP and fails on migration errors |
| P09.2 populated extraction upgrade | green for named combinations | `scripts/test-consumer-upgrade.sh`, `tests/Consumer/upgrade.php`, `tests/Consumer/receipts/upgrade-*.json`; old packed core → new packed core/attachments/delivery, legacy attachment and outbox rows preserved. Laravel 11/12 on PHP 8.3 and Laravel 13 on PHP 8.4/SQLite pass; Laravel 13/PostgreSQL passes. ID-strategy variants are listed below |
| P09.2 migration ownership/parity | green for tested profiles | moved published migration filenames/SQL retained; `AttachmentStagingMigrationTest`, `MigrationReversibilityTest`, `ForumNamedPostgresTest`, populated packed upgrades |
| P09.2 public contracts | green | `PublicApiSnapshotTest`, cross-language fixture tests, PHP full suite and all client workspaces |
| P09.3 retained naming | green | `NamingRetainTest`, `docs/upgrade/p09-naming.md`; no unapproved rename, `class_alias` or in-place migration rewrite |
| P09.4 Reactions pilot | green | `ReactionServiceTest`, HTTP tests, API snapshot, `reactions-pilot.md`, ADR-0003; caller FQCNs remain real subclass bridges, no second capability moved |
| P09.4 architecture negatives | green | `ArchitectureGatesTest` and L1/L3/L4/resource/provider mutation fixtures; ADR-0004 allowlists |
| Quality gates | green | All six PHP 8.3/8.4 × Laravel 11/12/13 SQLite Pest combinations (counts in A06); PHP 8.4/PostgreSQL: 1695 tests, 1692 passed, 3 skipped, 6910 assertions; Composer lint/analyse/refactor; all client workspace tests, typechecks and builds |

The fresh-install matrix uses one fresh app and new archive hashes for each row. Two PHP 8.3 receipts were rerun locally after `php8.3-pdo-sqlite` became available; their `php_cli` values identify 8.3. The 13 PHP 8.4 rows were rerun after the final product edits. Historical PHP 8.2 receipts are outside the owner-updated D03 support policy.

## A22 and upgrade scope

The published ID strategies are `uuid7`, `ulid` and `bigint`. The populated packed upgrade runner now accepts `CHATOM_UPGRADE_ID_STRATEGY`; Laravel 13/SQLite and Laravel 13/PostgreSQL are exercised for all three. PHP 8.3 lower-profile upgrades run with the default `uuid7`. This is risk-based coverage of database, PHP/Laravel and ID-strategy seams, not a Cartesian claim for every feature combination. `MigrationReversibilityTest` covers rollback/rebuild; the extraction migration is forward-recovery by design, with no promised destructive `down()`.

## Must not infer

| ID | Boundary |
|:--|:--|
| PATH-NOT-ARTIFACT | Root path repositories and Pest do not prove distributable installs; use packed receipts |
| AUTOLOAD-NOT-BOOT | PSR-4 resolution does not prove provider discovery, config cache or migration |
| FRESH-NOT-UPGRADE | Fresh migrate and populated extraction upgrade are different receipts |
| SNAPSHOT-NOT-BEHAVIOUR | API shape is distinct from reaction, absence, delivery and migration behavior |
| NS-NOT-TABLE | Namespace placement does not change table ownership |
| DOWN-NOT-RECOVERY | Extraction uses retained migration identities and forward recovery, not a destructive rollback promise |
| WORKTREE-NOT-PUBLISHED | Local archives and green receipts are not Packagist publication, tags or split repositories |

## Obligation disposition

| IDs | Disposition |
|:--|:--|
| CH-202–CH-204, CH-207, A14 | Public names, actor value, forum post identity, schema builder and metadata names retained |
| CH-304, A01, A02 | Reactions pilot and architecture negatives protect the accepted graph; no broad layout rollout |
| A22, F11, UX07 | Fresh installs, populated upgrade on SQLite/PostgreSQL and three ID strategies, plus rollback/rebuild evidence; no full Cartesian claim |
| F14 | Local artifact evidence is ready; release publication/tagging remains P12 |
| N06, UX01 | Architecture diagrams and L0 package names corrected; core-only packed install and absence tested |
| CH-307, UX05 | New structural decisions have ADRs; historical comment sweep and reference consumer guidance remain P11 |

Rerun packed installs when package files, manifests, providers or the consumer runner change; populated upgrades when migrations, table owners or staging change; architecture negatives when boundaries/allowlists change; public snapshots and client checks when exported contracts change. The finite P10–P12 handoff is in `downstream-contract.md`.
