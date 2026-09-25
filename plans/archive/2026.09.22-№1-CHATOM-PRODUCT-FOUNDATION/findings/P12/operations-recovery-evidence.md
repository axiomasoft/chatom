# P12.3 operations and recovery evidence

Candidate `0.5.0`. Command: `scripts/p12-qualify-operations.sh`. Profile: packed `axioma-studio/chatom` `b8a323f7…` plus `axioma-studio/chatom-delivery` `e9c9afee…` in a fresh Laravel 13.10.1 app, SQLite, no `--apply`. Receipt: `tests/Consumers/P12/receipts/ux06-php84-l13-sqlite-operations.json` (`status: green`).

| Command | Exit | Declared outcome | Status |
|:--|--:|:--|:--|
| `chatom:doctor --format=json` | 0 | `ok: true`, read-only JSON | green |
| `chatom:repair PRJ-MEMBER-COUNT` (dry-run) | 0 | `outcome: dry-run`, count 0, digest `530fc5b4…` | green |
| `chatom:redrive` (dry-run, delivery package) | 0 | `outcome: dry-run`, rows `[]` | green |
| `chatom:restore-rehearse --database=sqlite` | 1 | `restore_not_disposable` | green (expected refusal) |
| `chatom:restore-rehearse --database=restore_probe` | 0 | disposable-connection inventory | green |

The core+delivery doctor reports `CAP-ATT-010` as informational because attachments are disabled. `DOC-SCHEMA.expected` excludes `chatom_attachments`, and `missing` is empty. Other findings are informational (`CAP-EXT-010`, `DOC-CONNECT-010`, `DOC-WORKER-010`).

`chatom:redrive` is supplied by the delivery archive. Every JSON command result has an empty `secret_markers` list. The operations qualifier computes the archive hashes it records and exits nonzero for a red receipt.

P10 budgets were unchanged. Restore did not call `migrate:down()`.
