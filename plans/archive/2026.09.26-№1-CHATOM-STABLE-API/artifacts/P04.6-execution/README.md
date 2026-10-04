# P04.6 — GREEN

All 19 domain events are final readonly Api payloads with views, typed ids and ActorRef. Six HTTP Resources serialize views; broadcasting, forum and search consume the projections. The single model-to-view mapping preserves row identity, raw/null JSON and nested-message omission. The bounded public message batch query avoids new companion Internal imports and N+1; primitive source cursor coordinates survive projection.

D-P04-X07 was accepted by the owner. D-P04-X08 records the bounded batch-read/projection seam. No Golden fixture, migration, HTTP endpoint or TypeScript API changed.

## Validation

- composer check: lint, PHPStan, Rector GREEN; 631 root tests passed, 4 existing skips. Subsequent affected deltas verified separately.
- composer test:packages: 1241 passed, 35 existing skips; every package dependency check GREEN.
- Final Golden: 84 passed, 1 existing skip, 1330 assertions. check-map GREEN and tests/Golden diff empty.
- API classification/manifest and docs gate GREEN. Baseline 572 -> 534, zero additions; no remaining domain-event R2/R5.
- Broadcasting DI delta: 31 passed/140 assertions; PHPStan, Rector and Pint GREEN.
- Final mapper repair delta: 593 core package tests passed; six focused persisted/event/wire tests passed/56 assertions; PHPStan, Rector and Pint GREEN.
- Two fresh independent Cursor Grok 4.7 high reviews. Round 1 found ArrayObject data loss; round 2 confirmed the repair and returned GREEN. Executor also repaired unloaded mention omission. RED logs reproduce both defects; GREEN logs prove persistence, snapshot isolation and query-free serialization. review-repairs.md documents adjudication.

review: cursor/grok-4.7/high GREEN

verification.json lists the isolated PHP 8.4 SQLite :memory: environment, commands and evidence hashes. candidate.patch/json bind the final product/test candidate; candidate-round1.patch/json preserve the first reviewed candidate. Validation reuses unaffected evidence and reruns changed paths. Initial/failed diagnostic logs are historical and are not GREEN proof.

The plan's four historic lint errors remain a visible non-gating baseline: old write-site notes and root read-budget contract. Unrelated owner findings/P01-P02-grok-audit.md is preserved. P04.4 owns remaining companion seam/internal crossings. Existing driver-profile skips are retained, with no claim of new live concurrency validation.
