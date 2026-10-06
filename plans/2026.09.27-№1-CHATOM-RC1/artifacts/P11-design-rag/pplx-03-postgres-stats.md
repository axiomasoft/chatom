# pplx-03 — PostgreSQL 17/18 statistics for the bench collector

**Tool:** perplexity-web search, 2026-10-06.
**Query:** PostgreSQL 17 docker postgres:17 enable pg_stat_statements shared_preload_libraries command -c;
pg_stat_statements columns changed in PostgreSQL 17 (shared_blk_read_time, stats_since, minmax_stats_since); pg_stat_wal
and pg_stat_io changes in PostgreSQL 18 wal_bytes

## Answer (condensed)

- `postgres:17` accepts server flags after the image: `command: [postgres, -c, shared_preload_libraries=pg_stat_statements,
  -c, track_io_timing=on, -c, track_wal_io_timing=on]`; then `CREATE EXTENSION IF NOT EXISTS pg_stat_statements` in the
  database that is read. Preload is mandatory (shared memory); changing it needs a restart. `compute_query_id=auto` suffices.
  Optional: `pg_stat_statements.track=all`, `pg_stat_statements.max=10000`; `track_planning=on` adds overhead under concurrency.
- PG17 renamed I/O timing columns: `blk_read_time/blk_write_time` → `shared_blk_read_time/shared_blk_write_time` (+ `local_blk_*`,
  `temp_blk_*`); new `stats_since`, `minmax_stats_since`; `pg_stat_statements_reset(userid, dbid, queryid, minmax_only)` 4th arg new in 17.
  Per-major SQL is required for a multi-version collector.
- Query for PG17 top-N: `SELECT queryid, calls, total_exec_time, mean_exec_time, shared_blks_read, shared_blks_hit …, wal_bytes, query
  FROM pg_stat_statements WHERE dbid = (SELECT oid FROM pg_database WHERE datname = current_database()) ORDER BY total_exec_time DESC LIMIT 20`.
- PG18 (2025-09-25): WAL I/O moved to `pg_stat_io` rows `object='wal'`; `pg_stat_wal.wal_bytes` (cluster WAL generated) stays in
  both 17 and 18; `pg_stat_statements.wal_bytes` = per-statement WAL. Do not substitute `pg_stat_io.write_bytes` for `wal_bytes`.
- Counters are cumulative: compute deltas between two snapshots and check reset boundaries; statistics may be cached inside a
  transaction (`stats_fetch_consistency`, `pg_stat_clear_snapshot()`) — snapshot outside long transactions.

Sources: postgresql.org/docs/17/pgstatstatements.html · postgresql.org/docs/release/17 · postgresql.org/docs/release/18 ·
postgresql.org/docs/18/monitoring-stats.html

## Impact

D26 §4: reference server PG 17 (D19 PLAN2 primary); collector SQL targets the PG17 column set and reads only columns present in
both 17 and 18 (`calls`, `total_exec_time`, `mean_exec_time`, `rows`, `shared_blks_hit`, `shared_blks_read`, `wal_bytes`) so the
same collector runs on 18; WAL from `pg_stat_wal.wal_bytes` delta; snapshots taken in autocommit sessions.
