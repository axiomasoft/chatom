# P02 support matrix (artifact consumers)

Owner: `tests/Consumer/matrix.json`  
Receipts: `tests/Consumer/receipts/*.json`  
Runner: `scripts/test-consumer-install.sh`

## D03 (evidenced)

- Owner amendment to D03 (2026-09-25): library floor is `php ^8.3` in the package manifests. PHP 8.2 cells and the old Pest-lock receipt are archived historical evidence, outside the current matrix.
- Lower supported cells are PHP 8.3/Laravel 11 and PHP 8.3/Laravel 12; the upper profile remains PHP 8.4/Laravel 13.
- PostgreSQL is the correctness DB profile; SQLite is the simple/test profile for consumer smokes.
- MySQL remains unsupported (no row).

## Rows

See matrix JSON for ids. Green rows install only from artifact zips (no `packages/*` path repo). Full-stack discovers core + forum + poll + voice providers. Companion rows install core plus one companion.

Pairwise rationale is in the matrix file; this is not a full Cartesian product.
