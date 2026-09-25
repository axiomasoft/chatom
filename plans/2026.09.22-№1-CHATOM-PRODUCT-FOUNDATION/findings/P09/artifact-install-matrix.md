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
