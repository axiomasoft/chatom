# P13.1 IA move dry run (2026-10-08, HEAD 8d6b2ac0, scratch worktree)

Commands (from repo root of a clean worktree):
```sh
php8.4 <artifacts>/move-docs.php $PWD <artifacts>/move-map.json
mkdir -p scripts/docs && cp <artifacts>/sync-package-docs.php scripts/docs/ && cp <artifacts>/config.ts docs/.vitepress/config.ts
php8.4 scripts/docs/sync-package-docs.php
# + remove claim UPG-NAMING-RETAIN from tests/Consumers/Docs/claim-manifest.json
php8.4 scripts/docs-claim-gate.php && php8.4 scripts/docs-claim-gate.php negative && php8.4 scripts/docs/sync-package-docs.php --check
(cd docs && npm ci && npm run docs:build)
```

Results: move report = dry-run-move-report.json (26 moved, 3 deleted, 54 relative links normalized, 121 links rewritten, 1 unlinked: release-truth.md [P09 naming]); sync published 9 pages; claim gate ok (fences 312, claims 14); negative ok; sync --check ok; vitepress 1.6.4 build complete (dead-link check passed).

Finding: editLink.pattern function is serialized to the client — it must not close over module constants (first build failed 'GITHUB is not defined'); config.ts artifact fixed.
Finding: generate-pipelines-doc.php regenerates only the region between <!-- chatom:pipelines --> markers; mover edits outside markers are safe.

## git diff --stat (tail)
 .github/ISSUE_TEMPLATE/config.yml                  |   2 +-
 README.md                                          |   4 +-
 SUPPORT.md                                         |   2 +-
 UPGRADING.md                                       |   4 +-
 docs/.vitepress/config.ts                          | 128 +++++++++++----------
 docs/advanced/extending.md                         |   6 +-
 docs/advanced/pipelines.md                         |   6 +-
 docs/advanced/plugins.md                           |   8 +-
 docs/advanced/schema.md                            |   2 +-
 docs/advanced/security.md                          |   2 +-
 .../adr/0001-package-structure-canon.md            |   2 +-
 .../adr/0002-partitioning-and-upgrade-path.md      |   4 +-
 .../adr/0003-reactions-feature-first-pilot.md}     |   2 +-
 .../adr/0004-architecture-gate-allowlists.md}      |   0
 .../adr/0005-operation-facts-at-package-seams.md}  |   0
 docs/architecture/core-boundary.md                 |  10 +-
 docs/architecture/layering-rules.md                |   8 +-
 docs/architecture/philosophy.md                    |   8 +-
 docs/architecture/structure.md                     |  10 +-
 docs/concepts/channels-and-messages.md             |   6 +-
 docs/{guide => concepts}/glossary.md               |  10 +-
 docs/concepts/members-and-grants.md                |   4 +-
 .../per-viewer-projection.md                       |   8 +-
 .../reactions-pins-mentions.md                     |   0
 docs/concepts/spaces.md                            |   8 +-
 docs/{guide => getting-started}/installation.md    |  10 +-
 docs/{guide => getting-started}/introduction.md    |  10 +-
 docs/{guide => getting-started}/quick-start.md     |   8 +-
 docs/{guide => how-to}/configuration.md            |  18 +--
 docs/{guide => how-to}/privacy.md                  |   4 +-
 docs/{guide => how-to}/retry-and-reconnect.md      |   0
 docs/index.md                                      |   8 +-
 docs/{guide => operations}/diagnosis.md            |   2 +-
 docs/{guide => operations}/recovery.md             |   2 +-
 .../commands.md => operations/schema.md}           |   2 +-
 docs/reference/config-schema.md                    |   4 +-
 docs/reference/data-model.md                       |   4 +-
 docs/reference/drivers.md                          |  16 +--
 docs/reference/events-and-commands.md              |  22 ++--
 docs/reference/events-wire.md                      |   4 +-
 docs/reference/release-truth.md                    |   8 +-
 docs/reference/rest-api.md                         |   6 +-
 docs/reference/rest-wire.md                        |   2 +-
 docs/reference/wire-versioning.md                  |   2 +-
 docs/upgrade/p08-attachment-staging.md             |  37 ------
 docs/upgrade/p08-forum-connection.md               |  21 ----
 docs/upgrade/p09-naming.md                         |  18 ---
 .../attachments/docs}/attachments-and-search.md    |   0
 .../attachments/docs/index.md                      |   2 +-
 .../broadcasting/docs/index.md                     |   6 +-
 packages/core/js/core/realtime.ts                  |   2 +-
 packages/core/js/core/transport.ts                 |   2 +-
 .../forum.md => packages/forum/docs/index.md       |   6 +-
 .../poll.md => packages/poll/docs/index.md         |  18 +--
 .../presence.md => packages/presence/docs/index.md |   2 +-
 .../voice-message/docs/index.md                    |   6 +-
 .../webhooks.md => packages/webhooks/docs/index.md |   2 +-
 .../webhooks/docs/outbox-and-relay.md              |  10 +-
 tests/Arch/glossary-forbidden.json                 |  18 +--
 tests/Consumers/Docs/claim-manifest.json           |  72 +++++-------
 60 files changed, 260 insertions(+), 338 deletions(-)
