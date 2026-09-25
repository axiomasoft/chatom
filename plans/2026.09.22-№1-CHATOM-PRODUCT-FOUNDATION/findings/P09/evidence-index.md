# P09 evidence index

Row-addressable index of P09.1–P09.4. Owners are linked. Manifests, schemas
and consumer logs are not copied. A later phase may rely only on the status
in this file.

Compatibility mode stays `migration/deprecation`. This index does not rerun
suites and does not repair red or missing carriers.

## Environment binding

| Field | Value |
|:--|:--|
| Committed product HEAD | `9afdff5` (`feat: colocate Reactions behind subclass FQCN bridges`) |
| P09.4 product | that commit: Reactions under `packages/core/src/Reactions/`, ADR-0003/0004, architecture gates |
| P09.2 product | uncommitted worktree: `packages/{full,delivery,attachments,presence,search,push}/` plus engine deletions |
| P09.3 product | uncommitted `docs/upgrade/p09-naming.md` and `tests/Feature/NamingRetainTest.php` |
| P09.1 docs | uncommitted `decisions/D24.md` and `findings/P09/*` contract files |
| Batteries packed proof | `tests/Consumer/receipts/cell-php84-l13-sqlite-batteries.json` observed `2026-09-24T20:10:25Z` (untracked) |
| Core packed proof after extraction | `tests/Consumer/receipts/cell-php84-l13-sqlite-core.json` observed `2026-09-24T20:09:54Z` |
| Stale P02 packed proofs | `full` / `forum` / `poll` / `voice` receipts dated `2026-09-23`, artifacts are pre-extraction engine+forum+poll+voice zips |
| `cell-php84-l13-pgsql-core` | absent from `tests/Consumer/receipts/` at index time |

Two trees must not be folded. HEAD still ships delivery, attachments,
presence, search and push inside the engine. The worktree implements D24
extraction. A green root Pest run on either tree is not the other tree.

## Must not infer

| Row | False reading | Actual guarantee |
|:--|:--|:--|
| PATH-NOT-ARTIFACT | Monorepo path repositories or a green root install prove Packagist | Packed proof is `scripts/test-consumer-install.sh` + a cell receipt |
| AUTOLOAD-NOT-BOOT | PSR-4 autoload means the provider booted | Boot/discovery is the consumer receipt or `CoreOnlyBootTest` |
| ALIAS-NOT-BC | `class_alias` is caller compatibility | D24 forbids it as the bridge. P09.4 uses real subclasses at old FQCNs |
| FRESH-NOT-UPGRADE | A fresh SQLite migrate equals a populated upgrade | MIG-EXTRACT overlap is specified; no populated upgrade receipt exists |
| SNAPSHOT-NOT-BEHAVIOUR | Public API snapshot bytes prove reaction or install behaviour | Snapshot is `API-*` shape. Behaviour is the named Pest / consumer row |
| NS-NOT-TABLE | A namespace rule is table ownership | Table owners are `TBL-*`. Gates catch `Schema::table` of a foreign name |
| PILOT-NOT-ROLLOUT | Reactions colocation mandates Memberships/Messages | Pilot recommendation is Retain. NAME-LAYOUT stays rejected |
| DOWN-NOT-RECOVERY | A reversible `down()` recovers a destructive transform | NAME-* have no transform. MIG-EXTRACT has no `down()`; recovery is rerun-create or backup restore |
| HEAD-NOT-WORKTREE | `9afdff5` contains the extracted companions | Extraction packages are untracked. HEAD is the Reactions pilot on the unextracted engine |
| STALE-RECEIPT-NOT-P09 | A 2026-09-23 `full`/`forum`/`poll`/`voice` receipt proves P09.2 | Those zips predate extraction. Post-extraction packed proof is batteries + re-run core |

## P09.1 carriers (D24 freeze)

Journal `383ccd1b246cdb064b78adb7ffc240bd6eb4511a949c54ddeb5b32237ca339fe`.
No product code.

| Carrier | Status | Class | Owner | Invalidation |
|:--|:--|:--|:--|:--|
| PKG-* / EDGE-* / TBL-* | green | shape | `package-evolution-contract.md`, D24 | A new Composer name or table owner without a D24 row |
| API-* families | green | shape | `public-internal-map.md` | Treating a P00/P02 registry symbol as internal because no in-repo caller exists |
| NAME-* / MIG-* / ADR-POLICY | green | shape | `naming-migration-matrix.md` | Implementing a retain row as a rename |
| Target docs vs tree | green as of P09.1 | shape | D24, `research/P09-source-register.md` | P09.2 docs edit is a later overlay (`DOC-CORE-SPELLING`) |
| Caller vs implementer BC | green | shape | `public-internal-map.md` | Collapsing the two columns |
| Mixed-version / recovery named | green | shape | MIG-EXTRACT order in the matrix | Claiming a promised `down()` |
| Upstream P00–P08 joins | green | shape | Consumed-upstream table | Dropping a P07 schema-path or P08 actor-column join |
| Source claims RAG:✅ or `[UNVERIFIED]` | green | shape | `research/P09-source-register.md` | Treating Perplexity synthesis as implementation |
| Unresolved public/data choice | green | shape | all NAME-* retain | Reopening NAME-MEMBER or NAME-ACTOR without a new decision |

## P09.2 carriers (artifacts)

Journal `b1f45e7602884af6609438356e3516e66c048ed7cc74edb47cad55c7e9973aaf`.
Close recorded three proofs. Remaining Validation clauses are indexed here,
not hidden.

| Carrier | Status | Class | Owner | Artifact / profile | Fresh / upgrade / mixed | Invalidation |
|:--|:--|:--|:--|:--|:--|:--|
| Engine identity | green | source-shape | `packages/core/composer.json` | `axioma-studio/chatom`, illuminate-only require, search/push `suggest` | n/a | Engine `require` of a companion |
| Metapackage graph | green | source-shape | `packages/full/composer.json`, `PackageGraphTest` | `chatom-full` requires engine+delivery+attachments+presence at `self.version` | n/a | Search or push on that require list |
| Forum/poll/voice constraint | green | source-shape | those `composer.json` | `axioma-studio/chatom: ^0.1`; voice also `chatom-attachments: ^0.1` | manifest-only | Restoring `*` as supported |
| Core-only absence | green | behaviour | `tests/Feature/CoreOnlyBootTest.php` | engine provider alone; search/attachment/presence URIs and `chatom:relay` absent; drivers `null`/`array` | worktree, not HEAD | HEAD engine still registers those routes |
| Batteries packed install | green | artifact-install | `cell-php84-l13-sqlite-batteries` | PHP 8.4 / Laravel 13 / SQLite; zip SHA-256 in the receipt | packed zips from the worktree | Using path repositories as this cell |
| Core packed install after extraction | green | artifact-install | `cell-php84-l13-sqlite-core` observed `2026-09-24T20:09:54Z` | same PHP/Laravel/SQLite; zip set includes the new companions | packed | The 2026-09-23 core receipt |
| Each companion packed install | missing | artifact-install | matrix rows `cell-php84-l13-sqlite-{delivery,attachments,presence,search,push}` | declared; no receipt files | n/a | Batteries as those five cells |
| Forum+poll combined | missing | artifact-install | `cell-php84-l13-sqlite-forum-poll` | declared; no receipt | n/a | Separate 2026-09-23 forum and poll receipts |
| Voice+attachments packed | missing | artifact-install | voice cell after extraction | 2026-09-23 voice receipt has no attachments zip | n/a | Pre-extraction voice receipt |
| Provider discovery | partial | behaviour | batteries receipt (four providers) | batteries cell | not config-cache | Autoload as discovery |
| Boot / config-cache / migrate | missing | behaviour | P09.2 Validation | not in the close note | n/a | `CoreOnlyBootTest` as config-cache |
| Fresh/upgraded schema parity | missing | migration | MIG-EXTRACT | published filenames moved, not edited | no populated P02-profile upgrade | Fresh SQLite as upgrade |
| P02 PostgreSQL profile | missing | artifact-install | `cell-php84-l13-pgsql-core` | file absent | n/a | SQLite batteries as Postgres |
| Public snapshots after extraction | partial | shape | `tests/Arch/__snapshots__/*` modified in worktree | P09.4 snapshot green is commit `9afdff5` | extraction snapshot uncommitted | HEAD snapshot as the extracted graph |
| Architecture negatives | green | architecture | P09.4 gates (committed) | L1/L3/L4 + resource I/O + provider `register()` | mutation fixtures | Allowlist as a licence to import internals |
| Composer lint / analyse / refactor / CI | missing | shape | P09.2 Validation | not in the close note | n/a | A green Pest file as analyse |
| Product commit | missing | source-shape | git | extraction untracked | n/a | Journal closed-green as a commit |

Returned to P09.2: per-companion and forum-poll packed cells, voice after
attachments, PostgreSQL core cell, config-cache/migrate, populated upgrade,
Composer/CI close evidence, and a product commit.

## P09.3 carriers (naming)

Journal `052ca61dbde15ec5ddd216cee4cb0f5a58bb3a19cee7f4d76b16cb5102b3bf0f`.
Every NAME-* verdict is retain, so there is no rename to prove.

| Carrier | Status | Class | Owner | Compatibility | Invalidation |
|:--|:--|:--|:--|:--|:--|
| Retain spellings | green | behaviour | `NamingRetainTest` (untracked) | `ChannelMember`, `Panel`, `PanelTablesBuilder`, table `chatom_members` | A PHP rename without a new decision |
| NAME-ACTOR column | green | data | same test + D23 | `accepted_by_member_id` text still in `ForumTopic` | Column rename |
| Upgrade note | green | docs | `docs/upgrade/p09-naming.md` (untracked) | mixed-version is the unchanged spelling; recovery is redeploy | Treating the note as a data migration |
| Forward migration / `class_alias` | green | migration | close note | none added | Adding either without D24 |
| Published migration edit | green for P09.3 | migration | no NAME-* SQL | P09.2 moved files is MIG-EXTRACT, not a P09.3 rename | Folding those deletions into this item |
| Fresh/populated upgrade | n/a | migration | no transform | — | Inventing a backfill |
| Composer checks | missing | shape | close note | not recorded | The upgrade note as analyse |

## P09.4 carriers (Reactions pilot + gates)

Journal `58d15ccf5b378958d071369a08e551a3f521c3cc3278f81868f7ed7ccae60ab4`.
Commit `9afdff5`.

| Carrier | Status | Class | Owner | Invalidation |
|:--|:--|:--|:--|:--|
| Colocation | green | source-shape | `packages/core/src/Reactions/` | Moving a second capability |
| FQCN bridge | green | caller-public | ADR-0003 subclasses at old paths | `class_alias` as the only bridge |
| Contracts/enum/exceptions stay technical | green | shape | `reactions-pilot.md` | Relocating those snapshot identities |
| Routes / wire / schema / transactions | green | behaviour | D24 NAME-REACTIONS | A URI, table, or payload rename in the pilot |
| ReactionService | green | behaviour | `tests/Feature/ReactionServiceTest.php` | Behaviour change folded into the move |
| Reaction HTTP | green | behaviour | `tests/Feature/HttpAccessLayerTest.php` | Same |
| Public snapshot | green on `9afdff5` | shape | `tests/Arch/PublicApiSnapshotTest.php` | Extraction snapshot as this proof |
| Gate L1 core→companion | green | architecture | `ArchitectureGatesTest` + `fixtures/gates/core-companion` | Empty live tree without the failing fixture |
| Gate L3 internal-core import | green | architecture | `fixtures/gates/internal-core` | Companion `use` of `Chatom\Reactions\` |
| Gate L4 foreign-table write | green | architecture | `fixtures/gates/foreign-table` | Core `Schema::table('chatom_forum_topics')` |
| Resources without I/O | green | architecture | `fixtures/gates/resource-query` | `DB::` in a `*Resource.php` |
| Config-cache-safe `register()` | green | architecture | `fixtures/gates/invalid-provider` | `loadRoutesFrom` in `register()` |
| Pilot recommendation | green | shape | `reactions-pilot.md` | Expand on this evidence |
| ADR-0003 / ADR-0004 | green | docs | `docs/adr/` | Allowlist change without the ADR |
| Second capability moved | green (none) | source-shape | close note | Memberships/Messages colocation |
| Composer checks | missing | shape | close note | Pest as analyse |

## P09.1–P09.4 Validation / deliverable map

| Item | Declared carrier | Index row | Status here |
|:--|:--|:--|:--|
| P09.1 | every package/edge/family/name/table has a D24 disposition | PKG-*/EDGE-*/API-*/NAME-*/TBL-* | green |
| P09.1 | target docs actual/target, no contradiction | P09.1 target-docs row; later `DOC-CORE-SPELLING` | green then, partial now |
| P09.1 | caller vs implementer BC | API map | green |
| P09.1 | mixed-version / recovery named | MIG-EXTRACT | green (specified) |
| P09.1 | upstream rows join | Consumed-upstream table | green |
| P09.1 | RAG:✅ or `[UNVERIFIED]` | source register | green |
| P09.1 | no unresolved public/data choice | NAME-* retain | green |
| P09.1 deliverable | D24 + three findings + source register | those files | green (uncommitted) |
| P09.2 | core-only / metapackage / each companion / forum+poll / voice+attachments | P09.2 table | green / green / missing / missing / missing |
| P09.2 | declared deps, providers, boot/config-cache/migrate | graph + batteries + missing config-cache | partial |
| P09.2 | absent companions | CoreOnlyBootTest | green on worktree |
| P09.2 | fresh and upgraded schema parity | missing | missing |
| P09.2 | snapshots / fixtures compatible | partial (HEAD vs worktree) | partial |
| P09.2 | architecture negatives | P09.4 | green |
| P09.2 | Composer + CI | missing | missing |
| P09.2 deliverable | independently installable artifacts | worktree packages + batteries cell | partial (uncommitted, incomplete cells) |
| P09.3 | implemented rename outcomes | none implemented | n/a green |
| P09.3 | fresh/populated / mixed-version / recovery | retain = same names | green |
| P09.3 | no non-approved naming diff | NamingRetainTest + upgrade note | green |
| P09.3 deliverable | upgrade/ADR records | upgrade note; no new ADR (no rename) | green |
| P09.4 | reaction tests + snapshot | P09.4 table | green on `9afdff5` |
| P09.4 | mutation fixtures fail then pass | gate rows | green |
| P09.4 | expand/retain/stop | Retain | green |
| P09.4 | no second capability | none | green |
| P09.4 deliverable | pilot + gates + ADRs | committed | green |

## Obligations

| ID | Status | Disposition | Owner |
|:--|:--|:--|:--|
| CH-202 | green | `ChannelMember` / `chatom_members` / config `members` retained. Glossary Membership is not a type | NAME-MEMBER |
| CH-203 | green | `accepted_by_member_id` spelling retained; value is an Actor key (P08 DATA-ACTOR) | NAME-ACTOR |
| CH-204 | green | Forum Post is public language for a Message. No second table or class | NAME-FORUM-POST, P11 docs |
| CH-207 | green | `PanelTablesBuilder` retained in the engine for engine tables | NAME-SCHEMA |
| CH-304 | green | Architecture tests fail on injected L1/L3/L4/resource/provider mutations, then pass | P09.4 gates |
| CH-307 | deferred | New structural notes are ADR-0003/0004. Historical comment sweep is P11.4 | ADR-POLICY |
| A01 | green | Reactions pilot measured; recommendation Retain; no repository-wide feature-first | `reactions-pilot.md` |
| A02 | partial | Direction gates are committed. Packed companion artifacts and the extraction commit are not | P09.2 missing rows + P09.4 gates |
| A14 | green | Boolean/timestamp/metadata/state spellings retained; cost recorded as none | NAME-A14 |
| A22 | missing | Fresh/upgrade/rollback across ID strategies and feature combinations was not run | returned to P09.2 |
| F11 | partial | Contract and batteries/core packed cells exist. Per-companion and forum-poll cells do not | P09.2 |
| F14 | partial | Artifact install started (batteries + core). Snapshots on HEAD. Release/publication is P12 | this index, P02, P12 |
| N06 | partial | D24 labels actual vs rejected target. Worktree `structure.md` still contains a `chatom-core` ASCII tree | `DOC-CORE-SPELLING` → P09.2 docs / P11 |
| UX01 | partial | L0 is `composer require axioma-studio/chatom` with null drivers. Proven on worktree `CoreOnlyBootTest` and the 2026-09-24 core cell, not on HEAD | P09.2, P11.2 guide |
| UX05 | partial | Implementer surface is API-CONTRACTS/FACADE/EXT plus ADR-0004. No new reference consumer app | P11.2 |
| UX07 | partial | NAME-* mixed-version is same spellings. MIG-EXTRACT overlap is specified, not packed-run. Restoration is backup, not `down()` | P09.2, P11.4, P12 |

## D24 agreement

| Surface | Agreement | Where it does not |
|:--|:--|:--|
| Artifacts | Worktree composer files match PKG-* / EDGE-* | Uncommitted. HEAD still has those bytes in core. Per-companion packed cells missing |
| Providers | Engine extra.laravel.providers stays `ChatomServiceProvider`. Batteries receipt names four providers | Config-cache not recorded. HEAD still boots companion routes from core |
| Runtime | CoreOnlyBootTest: absent search/attachment/presence/relay; null/array drivers | That test is untracked and fails as a description of HEAD |
| Schema | Table names and primary keys retained. Published filenames not edited in place. Reactions table unmoved | No populated upgrade receipt. P09.2 file moves are uncommitted |
| Tests | P09.4 reaction/HTTP/snapshot/gates green on `9afdff5`. Graph/absence/retain tests exist untracked | Composer analyse/CI not in close notes |
| Docs | D24 + upgrade note + ADR-0003/0004. Architecture pages gained Actual-versus-target headers | `docs/architecture/structure.md` later ASCII tree still lists `chatom-core` and `chatom-forum` |

`DOC-CORE-SPELLING` is returned to P09.2 (docs overlay), not a new D24 branch.
The accepted graph does not change.

## Contradiction scan (2026-09-25)

| ID | What collides | Resolution |
|:--|:--|:--|
| C-HEAD-EXTRACT | Journal P09.2 closed-green vs git HEAD without those packages | Index both. Packed/L0 claims bind to the worktree. HEAD is P09.4 only |
| C-STALE-FULL | `full`/`forum`/`poll`/`voice` receipts green dated 2026-09-23 | Not P09.2 evidence. Use batteries + re-run core only |
| C-DOC-TREE | D24 rejects `axioma-studio/chatom-core`; `structure.md` tree still draws it | Docs drift. P09.2/P11. Not a package rename |
| C-JOURNAL-CELLS | P09.2 Validation named every companion cell; close listed three proofs | Missing cells stay missing. Not filled by batteries |

No red packed cell is recorded as green. No green root suite is used to
cover a missing companion install.

## Freshness

| Proof | Rerun when |
|:--|:--|
| `PackageGraphTest` / composer files | Require/suggest/metapackage edges change |
| `CoreOnlyBootTest` | Engine routes, relay, or default drivers change |
| batteries and post-extraction core cells | Package files, providers, or `scripts/test-consumer-install.sh` change |
| missing companion / forum-poll / pgsql cells | When P09.2 supplies them; not by rerunning Pest |
| `NamingRetainTest` / upgrade note | A NAME-* spelling changes |
| ReactionService / HTTP / snapshot | Reaction behaviour or public FQCN set changes |
| `ArchitectureGatesTest` fixtures | Layering rules or allowlists change |

Do not rerun unaffected P00–P08 suites to refresh this index.
