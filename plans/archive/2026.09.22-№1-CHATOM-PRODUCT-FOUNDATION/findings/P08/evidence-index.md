# P08 evidence index

Current worktree verification, 2026-09-25. This replaces the pre-A06 snapshot of missing carriers. Evidence is bound to the uncommitted worktree and to the named local runs below, not to HEAD alone. Compatibility mode remains `migration/deprecation`. The independent audit and fixes are in [`A06`](../execution-audits/A06.md); D23 remains the product decision.

| Carrier | Result | Direct evidence and boundary |
|:--|:--|:--|
| P08.1 companion and identity contracts | green | `companion-lifecycle-contract.md`, `feature-matrix.md`, D23; topic = channel, post = message, accepted-by = actor key |
| P08.2 forum vote replay | green | `CastVoteAction`, `ForumVoteTest`, `clients/forum/src/vue/__tests__/composables.test.ts`; same desired ballot is unchanged, explicit `0` clears it |
| P08.2 taxonomy and rule integrity | green on supported SQLite/PostgreSQL profiles | `ForumPollIntegrityTest`, `ForumNamedPostgresTest`, `ForumIntegritySchema`; PostgreSQL triggers serialize parent changes and reject a concurrent cycle; model checks protect SQLite writes |
| P08.2 forum panel ownership and concurrency | green | `ForumNamedPostgresTest` on two isolated PostgreSQL databases: named connection for sidecars, vote/accept/moderation locks, rollback, ranking/read-state and populated rank-key upgrade |
| P08.2 poll convergence | green | `PollPostgresRaceTest`: competing vote and close block on the same parent row; rollback leaves ballots consistent; populated schema reapply rejects an empty option id |
| P08.2 forum+poll cross-panel integrity | green | `ViewerProjectionReadPathTest` on PostgreSQL; the forward poll migration removes the invalid FK to default messages while retaining the ballot→poll FK and owning-panel write checks |
| P08.2 cursor/order | green for keyset encoding | `ForumRankKey`, `ForumRankingTest`, `ForumNamedPostgresTest`; fixed-width rank key and `channel_id` tie-breaker. Feed remains live, not a snapshot |
| P08.2 absent companions and feature pairs | green for declared risk-based profiles | `CoreOnlyBootTest`, `PackageGraphTest`, 15 packed consumer rows in `tests/Consumer/receipts/`; forum, poll and voice each install independently; combined forum+poll and voice+attachments install |
| P08.2 forward/rollback | green for tested profiles | `MigrationReversibilityTest`, `ForumNamedPostgresTest`, `PollPostgresRaceTest`, `AttachmentStagingMigrationTest`; published migrations retained, forward corrections use new files |
| P08.3 structured content and Vue rendering | green | document validator/read-back tests, `clients/vue/src/__tests__/content.test.ts`; unknown nodes remain inert text, unsafe URL writes fail; all client tests/typechecks/builds pass |
| P08.3 validated attachment send | green | `SendMessageAttachmentsTest`, `AttachmentUploadTest`; only a staged token bound to panel/actor/channel finalizes, with server-owned metadata. Upgrade contract: `docs/upgrade/p08-attachment-staging.md` |
| P08.3 storage crash and sweep | green | `AttachmentSweepPostgresRaceTest`, `AttachmentUploadTest`; durable locator precedes bytes, upload/sweep lock and recheck the row, failed cleanup retries; optional validated retention is explicit |
| P08.3 purge/delivery | green | `AttachmentPurgeLifecycleTest`; pending/leased delivery blocks, suppressed permits purge, storage failure is retryable, metadata is removed after successful blob deletion |
| P08.3 media input limits | green for implemented controls | `AttachmentUploadTest`, `FfprobeAttachmentProbeTest`; byte-derived MIME, traversal/overwrite negative, bounded probe output/waveform and timeout. No new blanket retention policy |
| Shared quality gates | green | All six PHP 8.3/8.4 × Laravel 11/12/13 SQLite Pest combinations (counts in A06); PHP 8.4/PostgreSQL Pest: 1695 tests, 1692 passed, 3 skipped, 6910 assertions; `lint:check`, `analyse`, `refactor:check`; all client workspace test/typecheck/build |

The PostgreSQL-specific races were run on PostgreSQL 16 test databases: the general targeted set passed 9 tests/35 assertions; the named forum test passed 1 test/38 assertions. The full PostgreSQL suite also passed. These race tests skip on SQLite by design. Packed consumer evidence is separate from monorepo boot evidence. Current green matrix covers PHP 8.3/Laravel 11 and 12 on SQLite and PHP 8.4/Laravel 13 on SQLite/PostgreSQL. PHP 8.2 was removed from support by the owner's D03 amendment; its old receipts are historical.

## Must not infer

| ID | Boundary |
|:--|:--|
| BOOT-NOT-INSTALL | Root boot does not prove standalone installation; use a packed consumer receipt |
| FK-NOT-CYCLE | A parent FK alone does not stop a cycle; PostgreSQL trigger and model guard carry that rule |
| SNAPSHOT-NOT-RACE | A tally assertion is not a concurrency proof; use the PostgreSQL lock tests |
| MIME-NOT-BYTES | Client MIME and filename do not determine stored type or locator |
| ROLLBACK-NOT-BLOB | DB rollback does not delete bytes; staging/sweep handles recovery |
| PRESERVE-NOT-RENDER | Unknown nodes may round-trip but cannot be written as approved content or rendered as HTML |
| SOFT-NOT-PURGE | Soft delete and physical purge remain different operations |
| JSONB-NOT-INDEX | `$table->json()` is PostgreSQL `json`; forum search uses `tsvector`/GIN |
| LIVE-NOT-SNAPSHOT | Rank feed cursors are stable keys over a live feed, not a snapshot isolation promise |

## Obligation disposition

| IDs | Disposition |
|:--|:--|
| CH-203, CH-204, CH-208, A11 | Actor/topic/post identity and per-connection forum ownership enforced; JSON guide corrected |
| A12, A13 | Taxonomy cycle and rank-key invariants have SQLite and PostgreSQL evidence; query-plan tuning remains P10 |
| A17, A19 | MIME, traversal, overwrite, probe bounds, document writes and staged attachment authority have negative tests |
| F11, F12, N03, N09, N11, UX03, UX04 | Risk-based installs, absence, replay, docs, media and panel transitions are evidence-backed here; broader release proof is P12 |
| F14 | Publication, tags and remote package registry remain P12 and are not claimed by P08 |

Rerun forum/poll race and migration tests when schema, locking or panel connection changes; media tests when staging, storage or purge changes; packed rows when package files/providers change; client checks when wire fields or renderers change. P09–P12 may use the finite handoff in `downstream-contract.md`.
