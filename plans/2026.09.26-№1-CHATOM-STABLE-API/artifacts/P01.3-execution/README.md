# P01.3 execution evidence

Nine ownership manifests match design examples §11 exactly. Root Composer adds
`test:ownership` and the single unowned npm allowance, `playground`.
The AST scanner is independent of Laravel and plan artifacts; Testbench supplies
runtime table and route facts. The gate rejects new/stale violations, intersecting
surface declarations, and unresolved growth. Namespace prefixes use longest-prefix
resolution and allow nested prefixes. Four required negative fixture trees plus
behavioral controls cover signatures, named AsCommand attributes, config/publish
calls, exact class ownership, wildcard conflicts, and missing declarations.

Measured inventory: 537 PHP types, 36 tables (core 8, attachments 1, delivery 3,
poll 2, forum 22), 47 named routes, 21 event types, 13 commands, 3 config roots,
4 publish tags, 8 npm workspaces. facts.json contains all measured objects.
Baseline: 37 namespace violations, zero other categories, unresolved_count=0;
comparison to the 37-line design reference is exact. Baseline writing is a one-time
seed, refused for truthy CI values and when the output already exists.

Validation logs are adjacent. The complete sensitivity script runs through the
existing disposable PG17 wrapper and its actual _test identity preflight; all
gates pass, with the pre-existing optional GATE-DB-GUARD skip (legacy unit absent).
Ownership migrations always use SQLite :memory:, configured by OwnershipTestCase
before provider boot compiles panel connections. isolation.log also proves all
ownership tests pass with an unreachable incoming PG host and a non-test DB name:
no connection to that incoming database can be made. Temporary fixture trees and
baseline controls use unique process directories; DB cleanup owns exact container
and network IDs. No dependency version changed while refreshing ignored lock
metadata (all lock logs report zero installs/updates/removals).

Clarifications and repaired execution defects:
- Normative dossier D-P01-04/05 and examples §12 govern runtime tables/routes,
  resolving the item Code Guidance's static-only wording. OwnershipReport and
  OwnershipTestCase are necessary test-support files adjacent to OwnershipRegistry.
- Namespace manifests follow the exact examples §11, despite item prose suggesting
  additional legacy prefixes. Adding those prefixes would mask the required 37
  baseline violations. The explicit command-glob collision example in the item
  governs non-namespace overlaps; namespaces follow D-P01-06.
- Controller ownership uses repository-relative source paths: the absolute cwd
  contains /packages/chatom and initially misclassified 47 routes as package chatom.
  The baseline was seeded once; those erroneous route entries were removed after
  fixing the path resolver, and full runtime comparison confirms zero route errors.
- Forum connections compile at provider boot. Setting the default after boot is
  insufficient in PG; moving isolation into OwnershipTestCase fixed that defect.
- Shared envelope.json is a schema, not an event type. Other event schema filenames
  map first hyphen to a dot and later hyphens to underscores (viewer.extension_state).
- GATE-REGRESSION requires PG: SQLite skips its known-red concurrency reproducer,
  which appears as an unexpected pass in the legacy classifier. PG validation is
  used as in P01.1. Regression self-check diagnostics are now retained by the
  sensitivity script instead of discarded; its acceptance behavior is unchanged.
- Host PHP defaults to 128 MB, insufficient for the entire Arch suite. Run with
  php -d memory_limit=1G (root composer test already sets 1G).

P00 catalog differences are intentional: its 44 foreign namespace records include
8 types that actually belong to their companion prefixes; remove those and add
core ArrayPresenceStore owned by presence to obtain exactly 37. Config reads and
family identifier/file entries in P00 are not ownership declarations; this gate
checks 3 config roots and 21 wire keys. Runtime migrations replace unresolved
static table expressions, yielding 36 actual tables instead of P00's 28 static
entries. Dynamic config reads are outside the declaration scan, so unresolved=0.
All 537 PHP type facts match the catalog. No existing product violation is fixed
by this item and no old architecture gate is removed or weakened.

review: cursor/grok-4.6/high GREEN

Fresh review session `675bed7c-813c-4219-b085-26c8000634fc`; CLI result is in review-round1.json.
No actionable findings; three optional nits left as preferences. Final checks:
ownership 12 passed/88 assertions; Arch 73 passed/185 assertions; root composer
test 1741 passed/34 skipped/7381 assertions. Pint, PHPStan, Rector, all manifests,
exact catalog/reference comparisons, PG sensitivity and unreachable-PG isolation
controls pass. Existing dirty plan work is preserved outside the scoped implementation commit.

Plan bookkeeping: P01.3 terminal delivery and generated views are current; its
write-site annotation records both allow verdicts. Global plan-lint still reports
three inherited diagnostics outside this item: P01.1/P01.2 Completion Notes lack
write-site lines, and legacy plan root/contracts/read-budget-v1.md is absent.
Those pre-existing producer/plan contracts are preserved; no P01.3 diagnostic
remains. Exact output: plan-lint.log; scope classification: plan-structure.json.
