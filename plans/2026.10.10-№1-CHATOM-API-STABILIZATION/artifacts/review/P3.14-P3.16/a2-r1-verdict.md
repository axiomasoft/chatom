# A2 round 1 — P3.15 — verdict FAIL (3 findings: 2 confirmed + fixed, 1 expected)

Reviewer: Grok 4.7 / high, session `01a14113-2200-77d1-b4f7-b0f288d775e0` (jsonl `a2-r1.jsonl`, exit 0, 1024 s). Route proof: `modelId: grok-4.7`, `~/.grok/sessions/…/updates.jsonl`.
Raw result: `a2-r1-raw.md`.

| # | Sev | Finding | Executor decision |
|:-:|:-:|:--|:--|
| 1 | High | Consumers gates red on committed receipts (missing rows, no `profile`/`evidence`, no `subpaths`, stale `no_delivery_provider`) | EXPECTED, known at session entry (receipts are written by V1/V2/V3). Resolved by running the matrix, the TypeScript and Laravel consumers, and committing the receipts. |
| 2 | Med | `cell-php84-l13-pgsql-full` is in the matrix but CI runs only `pgsql-core` | CONFIRMED (`ci.yml` job `consumer-install-postgres`). Fixed: job is a matrix of both rows. |
| 3 | Low | `classmap_authoritative` is `is_file(autoload_classmap.php)`, true after plain `--optimize` | CONFIRMED. Fixed: receipt reads `setClassMapAuthoritative(true)` from `vendor/composer/autoload_real.php`. |

Smoke defects found by the first execution of the scripts (not by the reviewer; fixed in the same commit): migration paths contain `src/../` (realpath), `Http::recorded()` is a Collection.
