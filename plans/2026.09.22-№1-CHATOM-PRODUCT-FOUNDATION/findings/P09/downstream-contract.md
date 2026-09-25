# P09 downstream structure contract

What P10–P12 may rely on from P09, and what they must not infer.
Row detail stays in `findings/P09/evidence-index.md`.

Change control: a different product meaning needs a decision and a delta row
here. Mode stays `migration/deprecation`.

## Must not infer

| Row | False reading | Actual guarantee |
|:--|:--|:--|
| PATH-NOT-ARTIFACT | Path install or a green monorepo suite is a published artifact | Packed proof is a cell receipt from `scripts/test-consumer-install.sh` |
| AUTOLOAD-NOT-BOOT | Autoload equals provider boot | Boot is `CoreOnlyBootTest` or a consumer receipt |
| ALIAS-NOT-BC | `class_alias` is full caller BC | P09.4 bridge is a real subclass at the old FQCN |
| FRESH-NOT-UPGRADE | Fresh migrate equals populated upgrade | MIG-EXTRACT overlap is specified, not receipt-backed |
| SNAPSHOT-NOT-BEHAVIOUR | Snapshot bytes prove behaviour | Shape vs Pest/consumer rows stay separate |
| NS-NOT-TABLE | Namespace rule is table ownership | `TBL-*` plus L4 foreign-table gate |
| PILOT-NOT-ROLLOUT | One pilot mandates the rest of core | Retain. Do not expand on this evidence |
| DOWN-NOT-RECOVERY | `down()` recovers a destructive transform | No NAME-* transform. MIG-EXTRACT has no `down()` |
| HEAD-NOT-WORKTREE | Commit `9afdff5` is the extracted graph | Extraction is uncommitted beside that commit |
| STALE-RECEIPT-NOT-P09 | 2026-09-23 forum/poll/voice/full receipts are P09.2 | Pre-extraction. Post-extraction packed proof is batteries + re-run core |

## Identities

| Kind | Identity | Not the same as |
|:--|:--|:--|
| Engine package | Composer `axioma-studio/chatom`, namespace `Chatom\` | `axioma-studio/chatom-core`, an empty metapackage |
| Batteries install | `axioma-studio/chatom-full` requiring engine+delivery+attachments+presence | Search or push inside that require list |
| Companion package | `axioma-studio/chatom-{delivery,attachments,presence,search,push}`, `chatom/{forum,poll,voice}` | A renamed vendor of forum/poll/voice |
| Table owner | One `TBL-*` row | The PHP namespace of a caller |
| Caller-public FQCN | P00/P02 registry + P09.4 subclass bridges | Implementer-internal `Chatom\Reactions\` types |
| Membership entity | `ChannelMember` / `chatom_members` | Glossary word Membership as a second type |
| Forum post | Message id | A post table |
| Accepted-by | Actor key in `accepted_by_member_id` | A membership-row id |
| Mixed-version window | Shared table names and primary keys while old engine and new companion overlap | A promised dual-write or `down()` |

## Assumptions P10–P12 must carry

1. D24 is accepted. Engine name, metapackage membership, and NAME-* retains do not reopen without a new decision.
2. Physical extraction exists in the worktree and is not in `9afdff5`. Release packaging must not treat HEAD as `chatom-full`.
3. Packed green cells after extraction are `cell-php84-l13-sqlite-batteries` and the 2026-09-24 re-run of `cell-php84-l13-sqlite-core`. Other matrix rows named by P09.2 have no receipt or are stale.
4. Architecture gates on `9afdff5` protect direction and foreign tables. They do not prove packed installs.
5. Forum vote toggle versus `COMP-ACT` remains the P08 recommended branch. P09 did not decide it.
6. Direct `AttachmentData` URL window remains P08. Attachments move without a second id.
7. N09 (`$table->json()` documented as jsonb) remains P08/P11.
8. P08.2 forum/poll forward migrations may still be uncommitted relative to `0e954d9`.

## P10 — operations

May rely on: table names and owners in `TBL-*`; reactions still on `chatom_reactions` in the engine; delivery tables owned by PKG-DELIVERY once extraction is committed; architecture L4 as the foreign-write tripwire; no new size/retention/latency number from P09; rank feeds and purge-wait still from P08.

Must not infer: query plans, a doctor, repair authority, or that SQLite batteries is a PostgreSQL upgrade. A22 (fresh/upgrade/rollback × ID strategies × feature combinations) is missing and stays a P09.2 hole until a named receipt exists. CH-305/CH-301 stay P10.

Finite IDs: `TBL-*`, `PKG-DELIVERY`, `PKG-ATTACH`, CH-304 (gates only), A22 (missing).

## P11 — developer guidance

May rely on: L0 command `composer require axioma-studio/chatom`; batteries `composer require axioma-studio/chatom-full`; NAME-* retain list in `docs/upgrade/p09-naming.md`; ADR-0003 (pilot, subclass bridge) and ADR-0004 (allowlists); Actual-versus-target headers in the three architecture pages; `capability_absent` is compiled absence; `feature_unavailable` 501 unused; HTTP schemas stay under `packages/core/resources/contracts/`.

Must not infer: `structure.md` ASCII trees that still say `chatom-core` / `chatom-forum` are the live install names (`DOC-CORE-SPELLING`); the comments guide already exists (UX01 remainder is P11.2); historical comments already point at ADRs (CH-307 is P11.4); a reference consumer already overrides without internals (UX05 is P11.2).

Finite IDs: NAME-*, `DOC-CORE-SPELLING`, UX01/UX05, CH-307, N06, ADR-0003, ADR-0004.

## P12 — release packaging

May rely on: this index, D24, batteries and post-extraction core cell SHA-256 maps, P09.4 commit `9afdff5`, architecture gate fixtures, compatibility mode `migration/deprecation`. Publication, tags, and split repositories were excluded from P09.

Must not infer: HEAD is an independently installable `chatom-full`; 2026-09-23 full/forum/poll/voice receipts are current; per-companion packed installs ran; mixed-version overlap of old engine + new companion was packed; `down()` exists; a green root suite substitutes for missing cells.

Finite IDs: PKG-*, EDGE-*, `cell-php84-l13-sqlite-batteries`, `cell-php84-l13-sqlite-core` (2026-09-24), missing `cell-php84-l13-sqlite-{delivery,attachments,presence,search,push,forum-poll}`, missing `cell-php84-l13-pgsql-core`, commit `9afdff5`.

## Whole-plan audit

May rely on: D24 dispositions, the obligation table, the contradiction scan, and the returned-to-P09.2 list. Audit Intent for P09 is direct-close-eligible. Residual risk that is not a new D24 question: uncommitted extraction, incomplete packed matrix, docs tree spelling.

Must not infer: this index is a product commit, a Packagist publication, or a second structural audit.

## Recommended D24 branch

None. Missing packed cells and `DOC-CORE-SPELLING` are execution/docs gaps on the accepted graph, not a new package or naming choice.

## Rerun

| Proof | Rerun when |
|:--|:--|
| Composer graph / `PackageGraphTest` | Require/suggest/metapackage edges change |
| `CoreOnlyBootTest` | Engine routes, relay, or default drivers change |
| batteries + post-extraction core cells | Packaged files or the consumer script change |
| `NamingRetainTest` | A retain spelling changes |
| Reaction + snapshot tests | Reaction behaviour or public FQCN set changes |
| Architecture gate fixtures | Layering rules or ADR-0004 allowlists change |

Do not rerun unaffected P00–P08 suites to refresh this contract. Do not
treat a later green root Pest run as filling a missing companion cell.
