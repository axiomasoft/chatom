# P12 closure audit

Date: 2026-09-25

## Verdict

The plan is ready to remain closed. The lifecycle projection records every phase and item as Done, and the repaired `0.5.0` candidate satisfies every mandatory P12 gate. No tag, registry publication or deployment was performed.

## Findings and repairs

| Finding | Severity | Repair | Result |
|:--|:--|:--|:--|
| PostgreSQL membership race produced generic failures | high | preserved domain exceptions in the concurrent actor and provisioned the audit table in the fixture | green: 5 tests, 33 assertions |
| Core+delivery doctor required the optional attachments schema | high | compiled the default attachments feature against companion-package presence without changing the standalone panel default | green: packed doctor exits 0 |
| Vue wildcard theme export addressed source files omitted from the package | medium | changed the export to `dist/theme/*.css` and added packed resolution checks | green |
| Docs gate trusted historical `0.1.0` receipts | medium | moved the manifest and test to the P12 `0.5.0` receipts and current candidate identity | green |
| Candidate verification did not reject source or archive-listing drift | medium | verified per-package source and listing hashes against the frozen manifest | green |
| Operations qualification embedded stale hashes and could finish green after a failed step | medium | derived candidate hashes and propagated red status as a non-zero exit | green |

## Verification

- `composer test`: 1,763 tests; 1,731 passed; 7,287 assertions; 32 skipped.
- `composer lint:check`, `composer analyse`, and `composer refactor:check`: passed.
- `clients/vue`: `npm test` (94 tests), typecheck, and build: passed.
- `scripts/p12-qualify-packed.sh`: passed across the declared PHP/Laravel/database and npm consumer cells.
- `scripts/p12-qualify-operations.sh`: passed, including the expected restore-refusal branch.
- Candidate/docs P12 gate: 9 tests and 200 assertions passed; all 13 current P12 receipts are green.
- Disposable PostgreSQL 16 membership race: 5 tests and 33 assertions passed.

## Residual classification

SBOM, signing and attestation are absent and accepted for the local candidate freeze. The deferred items listed in the plan remain outside the accepted closure scope. Any later source, lockfile, generated-contract, migration or artifact change invalidates the corresponding evidence and requires the rerun map in `qualification-map.md`.
