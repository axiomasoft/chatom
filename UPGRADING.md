# Upgrading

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
