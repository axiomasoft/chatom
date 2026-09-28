# P02.6 execution — GREEN

Shared helpers live in `axiomasoft/chatom-testkit`. Every source package uses its own
vendor/autoloader and PackageTestCase; companions are not installed into core's dev
harness. Root owns Arch/Consumer(s)/Golden/Integration/Performance/Regression plus
root fixtures/support. Unit/Feature/Receipts root directories are gone. Golden bytes
and production PHP package code are unchanged.

## Completion notes

- Regenerated ownership on the current tree with the dossier's facts.php;
  `test-owner.tsv` records the post-P02.4 baseline (272 PHP files, including fixtures).
  Authored bundle/design inputs were not changed.
- Baseline root: **1,862 cases**. Existing package harnesses: **25 cases**. Total before:
  **1,887**. Total after: **1,887**. `counts.json` proves both count and case-name multiset
  parity. The dossier's root-only count cannot include existing package smoke tests;
  preserving both suites gives the complete conservation check.
- `moves.json` records the initial move map. `reclassified.json` records package tests
  whose isolated run proved a dependency on an undeclared companion. Such scenarios
  now live in Integration as allowed by the P02.6 failure playbook. PackageGraph,
  ContractFixtureParity and MakeExtension inspect root-owned manifests/fixtures and
  likewise remain root integration scenarios.
- Split existing case blocks without changing assertions: poll preset layering
  (Integration) versus poll registration (poll), presence driver config (Integration)
  versus forum config (forum), and delivery label guard (webhooks) versus core labels
  (core). Inline package fixture classes are extracted into autoloadable package-local
  `tests/Fixtures` classmaps for the existing dependency analyser.
- QueryTrace travels with QueryProbe, ProcessCrash with ConcurrencyScenario, and viewer
  fixtures with their core/integration consumers; these are shared helper dependencies,
  not duplicated helpers. Subprocesses load the invoking package autoloader and use
  testkit's ProcessWorker::bin path. Forum connection setup and the voice fake stay in
  their consuming harnesses. Testkit declares the existing schema/process/harness
  dependencies; optional attachments/poll fixtures name their optional companions.
- The stale factories autoload entry pointed to an absent directory with no factories.
  It was removed, rather than creating an empty path solely for the dependency scan.
- Updated root suite aliases, the fixture sensitivity path, and PostgreSQL CI entry
  points to retain their checks after relocation. PostgreSQL CI runs package tests
  before root tests. This is PHP test wiring only.

## Validation

`checks.json` hashes the GREEN check outputs. `composer test:packages` visits ten source
packages, including testkit (dependencies only; it intentionally has no tests). All nine
behavior suites pass with their own vendor. `composer check` passes lint, PHPStan, Rector
and root Pest; Arch and golden pass separately. No tests/Golden bytes changed.

PostgreSQL **18** was verified through a live preflight. Core: 32 passed, 2 intentional
guard/control skips. Forum: its named-connection lock/upgrade proof passes using two
isolated disposable test databases. Poll: its populated concurrency race passes.
Core/forum/poll run from their own package directories. The environment's existing
postgres:18 container hosts task-specific `chatom_p026_*_test` databases; other database
resources were untouched.

## Task runtime repair

Admission initially misread PHP namespace prefixes inside the authored Files annotation
as repository paths. Fixed at the owning Task source in local commit **d872ce55**, with
12 focused tests passing. The provider-attested prepare then admitted P02.6 successfully.
`task-repair.json` records the repair. The full shared Task suite has four unrelated
pre-existing failures: the same four reproduce with the original plan_evidence module
(1,225 baseline tests versus 1,226 candidate tests). They concern Claude adapter goldens
and legacy journal lint, and are non-gating for this scoped parser repair. Source repo
unrelated dirty changes are preserved; no fleet release or push was performed.

## Structural plan baseline

The final plan-lint reports five errors outside P02.6. A detached worktree at the
unchanged input HEAD reproduces exactly the same five: P01.1/P01.2 historic write-site
notes, the missing read-budget threshold carrier, and P02.7/P02.8 references to terminal
P01 item specs. Both lint outputs are saved. They are a visible non-gating foreign
baseline; this item introduced no new lint error. No unrelated design was rewritten.
