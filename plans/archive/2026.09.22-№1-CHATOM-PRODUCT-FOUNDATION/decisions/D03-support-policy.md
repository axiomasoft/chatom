---
id: D03
date: 2026-09-23
status: accepted
item: P02.1
items: [P02.1, P01.6]
supersedes: []
superseded_by: null
---
# D03 — PHP, Laravel, and database support policy

**Actor:** composer-2.5/high  
**Evidence:** `findings/P02/support-matrix.md`; `tests/Consumer/receipts/`; P00 `B-SUPPORT-*` and N05.

## Решение

The published library floor remains `php ^8.2`. Illuminate components stay on `^11|^12|^13`. PostgreSQL is the correctness database profile; SQLite is the simple and test profile. MySQL is not a support promise. Pest 4 requiring PHP `^8.3` on the monorepo dev graph is tooling drift (N05) and does not raise the library runtime floor.

## Почему

P00 declared D03 before executed consumer cells existed. P02.1 proves packed installs on clean Laravel apps without the monorepo autoloader. A red receipt records the Pest lock conflict without editing package `require.php` constraints.

## Consequences

P02.2+ may treat consumer receipts as support evidence. Raising the library floor requires an explicit owner decision, not lockfile drift alone.
