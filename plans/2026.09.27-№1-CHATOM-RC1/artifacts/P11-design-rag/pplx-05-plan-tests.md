# pplx-05 — EXPLAIN-based index assertions (PostgreSQL / MySQL 8.4)

**Tool:** perplexity-web search, 2026-10-06.
**Query:** PostgreSQL query plan regression tests: asserting index usage with EXPLAIN (FORMAT JSON) on small test datasets,
planner chooses Seq Scan on small tables, use ANALYZE and enable_seqscan=off to verify index usability; MySQL 8.4 EXPLAIN
FORMAT=JSON key field and access_type ALL

## Answer (condensed)

- Two distinct contracts: (1) **usability** on small fixtures — `ANALYZE <table>` then `SET LOCAL enable_seqscan = off` in the
  same transaction, `EXPLAIN (FORMAT JSON)`; proves the index *can* serve the query, not that production picks it;
  `enable_seqscan=off` discourages, cannot eliminate, Seq Scan and does not force a named index. (2) **natural choice** on
  representative data with default planner settings.
- Walk the plan tree recursively from `[0]["Plan"]` (`Plans` children); accept `Index Scan`, `Index Only Scan`,
  `Bitmap Index Scan`; match `Index Name`; for filter contracts require non-empty `Index Cond` covering the protected columns;
  for ORDER BY contracts do not require `Index Cond`. Scope to the intended relation (`Relation Name`/`Alias`) in joins.
- Never assert costs/row estimates/whole-plan snapshots; print the full plan on failure; negative control: drop the index in
  an isolated DB and confirm the assertion fails.
- `EXPLAIN (ANALYZE, BUFFERS, TIMING OFF, FORMAT JSON)` executes the statement (side effects!) — disposable DB only; buffer
  counters of a parent include children.
- MySQL 8.4: two JSON formats; pin `SET SESSION explain_json_format_version = 1`; table node fields `key` (chosen index,
  omitted when NULL) and `access_type` (`ALL` = full scan; `index` = full index scan, not selective). Find table nodes
  recursively. `FORCE INDEX` tests a hinted variant only.

Sources: postgresql.org/docs/current/using-explain.html · dev.mysql.com/doc/refman/8.4/en/explain-output.html ·
postgresql.org/docs/current/runtime-config-query.html · dev.mysql.com/doc/refman/8.4/en/explain.html

## Impact

D26 §5 / P11.3: PG usability tests (`enable_seqscan=off`, recursive walker, named index + `Index Cond` for filter rows) on
`DS-PLAN`; MySQL 8.4 `explain_json_format_version=1`, `key` = expected index and `access_type ∉ {ALL, index}` for filter rows;
natural-choice checks on the bench `ref` dataset (nightly, P11.5); negative control drops one index in the disposable DB.
