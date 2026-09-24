# P02 support matrix (artifact consumers)

Owner: `tests/Consumer/matrix.json`  
Receipts: `tests/Consumer/receipts/*.json`  
Runner: `scripts/test-consumer-install.sh`

## D03 (evidenced)

- Library floor stays `php ^8.2` (package manifests).
- Pest 4 / PHPUnit 12 lock on the monorepo root is N05 tooling drift, not a raised runtime floor (`cell-monorepo-php82-pest-lock` red receipt).
- PostgreSQL is the correctness DB profile; SQLite is the simple/test profile for consumer smokes.
- MySQL remains unsupported (no row).

## Rows

See matrix JSON for ids. Green rows install only from artifact zips (no `packages/*` path repo). Full-stack discovers core + forum + poll + voice providers. Companion rows install core plus one companion.

Pairwise rationale is in the matrix file; this is not a full Cartesian product.
