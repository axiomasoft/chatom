# P11 design — external research captures

Tool: perplexity-web `search` (owner: «если надо используй perplexity», 2026-10-06), design actor claude-opus-5-5.
Captures are provenance, not proof; the executor re-checks every `VERIFY-AT-EXEC` row of
`@plan/knowledge/research-P11-design.json` §1.4 on the execution date.

| Capture | Topic | Decision it feeds (D26) |
|:--|:--|:--|
| `pplx-01-object-storage.md` | MinIO CE distribution ended; S3-compatible CI alternatives | §2 object storage = SeaweedFS |
| `pplx-02-k6.md` | k6 2.x release line, summary/JSON output, executors | §3 HTTP load driver |
| `pplx-03-postgres-stats.md` | `pg_stat_statements` on postgres:17, PG17/18 column changes, WAL views | §4 metrics collector |
| `pplx-04-ci-regression.md` | perf regression in CI on hosted runners; query-count / plan tests | §6 CI gate shape |
| `pplx-05-plan-tests.md` | EXPLAIN-based index assertions, `enable_seqscan=off`, MySQL 8.4 JSON v1 | §5 query-plan tests |
| `pplx-06-profilers.md` | PHP 8.4 profilers (Excimer, SPX, Xdebug); serversideup/php tags | §2 app image, §7 hotspot evidence |
| `pplx-07-valkey.md` | Redis 8 licensing vs Valkey for Laravel 13 queue/cache | §2 queue/cache server |

Synthesis and impact on the item contracts: `@plan/knowledge/research-P11-design.json` §1.3.
