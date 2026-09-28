# P03.1 execution — closed GREEN

Implemented 295 moves and removed eight Reactions bridge classes using relayout.php. The regenerated map contains 33 core keep rows and 31 declared modules. No terminology changes or companion relayout was executed. Maps: ../P03/{base-ref.txt,module-map.csv}; exact design delta: map-delta.json.

## Verification

- PHP 8.4.25 container; sequential SQLite :memory: tests.
- composer check: lint:check, analyse, refactor:check GREEN; 606 passed, 4 skipped.
- composer test:packages: every package suite and dependency analyser GREEN (package summaries in packages.log).
- composer test:golden: 82 passed, 1 skipped (PostgreSQL-only schema); golden JSON bytes unchanged.
- ArchitectureGatesTest + ExampleSurfaceTest: 14 passed, 27 assertions. D21/L3 live checks and mutations GREEN.
- relayout.php verify --item=P03.1 exit 0; no old core Models directory or tracked Reactions bridge paths remain.
- test-quality-sensitivity.sh exit 0; residue growth/new-entry/excess-count controls and PHPStan baseline growth controls reject mutations. Existing DB-guard optional self-check is skipped by the script.
- docs-claim-gate.php positive and negative GREEN.
- baseline guard --base=<P03 phase base>: OK entries=1 base=1. Default main/origin-main comparison is an existing foreign RED: attachment SweepAttachmentsCommand's single property.notFound baseline entry predates this item and is unchanged (baseline-guard.log). No baseline keys needed translation; generated renames array is empty.
- plan-lint after waiting-state projection: only two existing P01 completion-note errors; owning handoff syntax repaired, no new lint errors (plan-lint-final.log).

## Accepted owner decision (D38)

The fixed pre-P02 snapshot acceptance is impossible against the post-P02 input: OutboundEventSink and OutboxConsumer are already exported. The actual delta is six added types and lost=[]; all eight target types remain exported. snapshot-before.php + snapshot-delta.log prove this.

The rule requiring no changes anywhere in tests/Golden also conflicts with the authorized namespace moves. Three PHP harness files need updated imports only (golden-harness.diff); all JSON REST/event/schema fixtures and rename-map.json remain byte-identical. No public wire changes.

Accepted under explicit delegated owner approval on 2026-09-28 (owner-authorization.md): six newly visible types plus two previously visible Outbox contracts, lost=[]; only the three PHP harness import changes are allowed under tests/Golden, with all golden data unchanged. D38 and the item acceptance are amended accordingly.

## Mechanical repairs and deviations

- Current exposure makes ContractFiles and OutboxWriter keep, ExtensionRegistry public. Other added map rows belong to P03.2 (Testkit and P02 additions) and were not executed.
- Post-P02 MakePanelCommandTest is under packages/attachments/tests/Feature and already uses full FQCNs; relayout strings updated the dataset. Core owns MakePanelCommandSmokeTest; its expected Message import was updated mechanically.
- Temporary Rector config restricted to package src/tests and root tests/scripts to avoid cyclic package vendor links; 605 files renamed successfully. No aliases were introduced.
- phpstan.neon's four-backslash NEON/regex FQCN was rewritten manually to the mapped Message name; the existing suppression still matches, with unchanged scope.
- CoreCompanionResidueTest translates historical inventory paths only through Git-proven renames and retains original patterns/limits; all five residue negative controls remain GREEN.
- Seven stale published migrations were removed from root Testbench and seven from package Testbench storage; authoritative source migrations are unchanged beyond mechanical FQCN updates.
- Temporary container lacked rg; installed ripgrep in that disposable runtime to run the existing Golden sensitivity check.
- Task namespace-prose parser fixed at its owning source, swissknifeman commit 3b4a0896; 12 evidence tests passed. Current plan runtime uses that source directly. No publication or fleet rollout.
- JS delta consists solely of five PHP-FQCN comments in core/types.ts; exported TypeScript behavior is unchanged.

- Task waiting receipt repair at owning source: swissknifeman commit d8458166; 34 delivery tests GREEN. Waiting resume is permitted for blocked/escalated subjects, completed GREEN subjects still reject replay.
- Prior attempt escalated pending D38. Owner delegated approval; attempt 2 closes GREEN. P03.2 remains a recommendation outside this invocation.
- Fresh acceptance checks: owner-validation-delta.json. Earlier complete Composer/negative-control results are reused only after proving all product inputs unchanged from d9eacef (validation-reuse.json). Existing plan-lint exits 1 on exactly two historical P01 errors; the declared no-new-errors criterion passes. Existing design-tool str_getcsv PHP 8.4 deprecation remains recorded; verify exits 0.

## Post-close successor preflight

Final projection recommends P03.2 and activates broader plan lint: in addition to two historical P01 completion-note errors, it reports the existing absent root/contracts/read-budget-v1.md and the P03.3 Input reference to terminal P01.5. These source declarations are unchanged by P03.1 and recorded for successor admission. The newly authored handoff Batch mismatch was repaired to canonical B03-A. No P03.1-local errors remain.
