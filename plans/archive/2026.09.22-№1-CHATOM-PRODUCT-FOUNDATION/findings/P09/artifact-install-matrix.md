# P09.2 artifact install matrix

D24 packages are real Composer artifacts. The engine stays `axioma-studio/chatom`. Batteries-included install is `axioma-studio/chatom-full`. Search and push are engine `suggest` entries and are not required by the metapackage.

`scripts/test-consumer-install.sh` packs each package with `composer archive` and installs that zip into a disposable Laravel app. Monorepo path repositories are not the proof. Profiles:

| Profile | Requires | Boot providers |
| --- | --- | --- |
| core-only | `axioma-studio/chatom` | engine |
| batteries | `axioma-studio/chatom-full` | engine, delivery, attachments, presence |
| delivery, attachments, presence, search, push | that one package | engine plus that package |
| forum-poll | engine, `chatom/forum`, `chatom/poll` | no new require edge between forum and poll |
| voice (existing row) | engine, `chatom/voice` | voice requires `axioma-studio/chatom-attachments` |

Absence: `tests/Feature/CoreOnlyBootTest.php` boots the engine provider alone. Search, attachment, and presence routes are absent. Drivers stay `null` / in-memory `array`. `chatom:relay` is not registered.

Moved migrations keep their published filenames and SQL. The new package loads them. Laravel skips a filename that an older engine already recorded. Fresh installs create the table from the same file.

## Verified 2026-09-25

All 15 green rows in `tests/Consumer/matrix.json` were rerun from new archives in separate disposable Laravel apps. Each run performed provider discovery, `config:cache`, migration and its profile smoke. The two PHP 8.3 rows used the actual PHP 8.3 CLI with SQLite; the other 13 used PHP 8.4 and include PostgreSQL core-only. Receipts bind each row to the CLI version and archive SHA-256 values.

`scripts/test-consumer-upgrade.sh` separately installs the fixed legacy core artifact, seeds an attachment and outbox record, upgrades to packed core/attachments/delivery, migrates and verifies preservation. It writes `tests/Consumer/receipts/upgrade-*.json` only after successful verification, with PHP version, ID strategy and archive hashes. It passes on PHP 8.3/Laravel 11 and 12/SQLite and PHP 8.4/Laravel 13/SQLite and PostgreSQL. The Laravel 13 checks cover `uuid7`, `ulid` and `bigint` on both databases. This is risk-based support coverage rather than every Cartesian feature combination. Extraction keeps migration identities; rollback of an extraction is not offered as a data recovery mechanism.
