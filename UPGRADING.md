# Upgrading

## 0.5.0 candidate

Not tagged and not published. Install only from the frozen `dist/p12.1` archives named in `findings/P12/candidate-manifest.md`. Do not treat a dirty worktree checkout as that candidate.

1. Install the same `0.5.0` generation for every package you enable. Mixed `0.5.0` engine with `0.1.0` forum is rejected.
2. Run forward migrations. Do not use `migrate:down()` as a restore.
3. Rehearse restore with `php artisan chatom:restore-rehearse --database=<disposable>`. The command refuses the panel's live connection. It does not cut production over.
4. `chatom:doctor` expects `chatom_attachments` only after `axioma-studio/chatom-attachments` is installed, or after the panel sets `attachments` on. Core alone does not require that table.
5. `chatom:redrive` is on the delivery package, not the engine zip. A core-only app will not register it.
6. Rollback of the extraction is not established. Recovery is forward migrate plus a disposable restore inventory.

## Earlier notes

Version-anchored package extraction and naming retain live in the docs:

- [Packed extraction upgrade](docs/upgrade/packed-extraction.md) — source/target
  0.1.0 archives, prerequisites, forward migrate, restore rehearsal, post-checks.
- [P09 naming](docs/upgrade/p09-naming.md) — spellings that stay (`ChannelMember`,
  `axioma-studio/chatom`, `chatom/forum`).
- Forum connection and attachment staging notes:
  [p08-forum-connection](docs/upgrade/p08-forum-connection.md),
  [p08-attachment-staging](docs/upgrade/p08-attachment-staging.md).

There is no generic “run migrations and you are upgraded” path. Extraction keeps
published migration filenames; `migrate:down()` is not a restore. Production
cutover is a P12 concern.

Release notes and git tags are not this file.
