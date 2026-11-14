# Review dispositions, 2026-11-14

This replaces the earlier list headed “Proposals left out of the branch”. Many of those
notes described real defects that subsequent commits or working changes have repaired;
others described supported behavior or contained an incorrect diagnosis. Changing a
successful response is not, by itself, a reason to keep a demonstrated correctness defect.

The implementation reviewed here consists of `analysis/latest-engines-faster-runs` through
`a2e349bb` plus the acceptance working changes. “Fixed” below means the relevant repair is
present in that code, not that every engine and workflow has passed. Independent findings,
focused checks and qualification evidence are recorded in [acceptance.md](acceptance.md).
The initial four-commit workload tally has a separate [historical scope](2026-11-13-run-metrics.md).

## CI, platform and measurement

| Original subject | Disposition and evidence |
| --- | --- |
| MySQL catalog proofs skipped on the sole 9.7 lane | **Fixed; server run completed.** `SchemaInspector::catalogVersionSupported`, `SchemaDoctorHarness::provable`, `TwoSpaceMatrixTest`, skip descriptions and applicability fixtures now include 9.7. The full MySQL 9.7.4 root suite subsequently passed; see the qualification ledger in `acceptance.md`. |
| Adopt PostgreSQL 19 or MySQL 26.10 | **Preserved support boundary.** As of the review, PostgreSQL 19 was RC2 and MySQL 26.10 an innovation release. The declared matrix remains PostgreSQL 18/MySQL 9.7; moving to another family needs qualification. |
| Relabel the benchmark capture from PostgreSQL 17 to 18 | **Refuted as a safe cleanup.** `bench/versions.lock.json` and the published capture describe the measured PostgreSQL 17 stand. CI's paired smoke can use 18 for both revisions without changing that historical capture. A new baseline requires a new capture. |
| Forum/voice-message run under root and owning-package bootstraps | **Retained distinct proofs.** Root composition and isolated package installation are different environments. No blanket removal of either composition was justified. |
| Third SQLite execution for coverage | **Retained coverage gate.** Coverage remains separate from correctness and portability. Parallelizing it needs an independently correct merged report; no coverage percentage was changed to claim speed. |
| Remove PHP 8.4 | **Preserved support contract.** The declared floor remains `^8.4`; 8.4 and 8.5 both run. |
| PostgreSQL repeatability harness and docs workflow gates | **Retained.** The concurrency rerun is explicitly a repeatability check. A docs dispatch needs its own gates even when normal CI also runs them. |
| Repeated lint, mutation, fixture and client commands | **Fixed without removing their owning gates.** `--p12-only` runs both mutation tests; lint retains ownership/fixture/support/docs controls. `check-clients.sh --after-quality` retains app/example, wire, pack and size checks after package quality. Node 24 retains its remaining independent JS checks. |
| Faster CI | **Structure verified; timing not measured.** The matrix has fewer engine cells, package jobs overlap root jobs, and static tests stay on SQLite. The final server runs are subsets, not five full root runs. No final before/after wall-time percentage is claimed. |
| Parallel server selector | **Independent acceptance defect, fixed.** Passing all selected paths positionally aborted ParaTest before any test. CI now consumes the same selection as a generated `Server` PHPUnit suite. `CiServerSuiteTest` executes the real parallel runner and verifies its JUnit cases. |
| Fresh Larastan source no longer accepts the tooling patch | **Independent acceptance defect, fixed.** The installer now selects the original qualified layout or the added 3.15 patch. Real PHPStan positive/negative and clean-apply/idempotence/refusal controls pass without changing the dependency range or suppressing diagnostics. |

Platform references: [PostgreSQL announcement](https://www.postgresql.org/about/news/postgresql-187-1712-1616-1520-1425-and-19-rc-2-released-3442/),
[MySQL family guide](https://dev.mysql.com/doc/refman/26.10/en/which-version.html).

## Webhooks, delivery and storage boundaries

| Original subject | Disposition and evidence |
| --- | --- |
| Treat all SQLSTATE `23000` errors as duplicate fanout | **Fixed.** `WebhookFanout` catches the framework's specific unique-constraint exception; unrelated integrity failures escape and roll back. A duplicate must resolve an existing delivery. |
| Webhook backlog reads the core outbox by table name | **Fixed.** `WebhookBacklogDoctorSlice` uses the core `OutboxWriter::pendingAgeSeconds` port. It retains the doctor field while core owns due-time, status and originating-space selection. ADR 0013 records the bounded public addition. |
| Read/write scanner misses typed connections, helpers, `query`, `from` and joins | **Fixed.** `WriteOwnership` resolves those forms; negative fixtures exercise foreign targets, changed FROM targets and ambiguous helper returns. Known table inventories were extended. |
| Delivery body projection throws outside the failure fence | **Fixed.** `DeliverWebhook` suppresses an invalid projection with `payload_invalid`; the reason is included in the plugin/telemetry contract. |
| Ambient HTTP proxy or literal-address curl resolve | **Fixed in branch commits.** Delivery stays pinned to the approved destination without inheriting an unrelated proxy or constructing an invalid literal-address resolve entry. |
| Repeated endpoint update/disable bumps destination revision | **Confirmed; retained lifecycle semantics.** `EndpointAudience` makes the revision part of suppression and records the lifecycle audit. The original note did not establish that every same-value call must be a no-op. Changing that rule needs an explicit delivery-lifecycle contract. |
| Empty delivery-handler map and aged pending rows | **Confirmed behavior, not an automatic defect.** `parkUnsupported` applies its grace period and live-worker support check before parking unsupported rows. Simply returning early would change recovery during deployments. |
| One outbox transaction per claimed page | **Confirmed; retained transaction boundary.** Failure rolls back the page so it can be retried. A savepoint per event would introduce a different partial-commit policy; the note did not demonstrate lost durable events. |
| Delivery row status versus metric outcome | **Preserved telemetry contract.** `Signals::deliveryState` uses `status=succeeded` and the lease label. It must not map the row status onto `MetricOutcome` or invent a `Succeeded` outcome. Dead-letter counts remain `dead`. |
| Agent reply lock order | **Implementation retained; concurrency qualification required.** Channel/trigger locks precede the delivery lease and reply revision lock. A real PostgreSQL proof, not inspection alone, qualifies this order. |
| Document keys named token, secret or password | **Confirmed; retained credential guard.** `DeliveryJson::rejectCredentials` is the existing delivery-envelope rule. Bypassing it would relax that rule rather than repair an independently demonstrated leak. |

## Attachments, polls and media

| Original subject | Disposition and evidence |
| --- | --- |
| Attachment token spelling differs from key rules | **Fixed.** Finalization uses `acceptsChatomKey`, then binds bigint keys consistently. Duplicate tokens are rejected. |
| Attachment index can resolve a different file | **Fixed with an appended schema step.** Finalization stores each send-list position; `AttachmentFileSource` orders by it and preserves the legacy created-at/key fallback. Frozen V1 was not rewritten. |
| Bigint row id becomes an enumerable object locator | **Fixed.** `AttachmentService` appends 24 random bytes independently of the row id; the upload token and storage key are separate. |
| Filename exceeds its database column | **Fixed.** Display metadata is capped to 255 characters; it does not form the storage key. |
| Unknown attachment type/string size becomes HTTP 500 | **Fixed.** Send rules validate the media enum and require a strict integer before DTO conversion. |
| Unlimited attachment list | **Fixed.** Send validation caps the list at 100 items, documented in the attachments guide. |
| Form uses only the default upload-size cap | **Fixed.** Form validation requires a file; the service applies the authoritative type/space allowance. Overrides no longer fail a default-only form limit first. |
| Noncanonical channel spelling in an object path | **Fixed at the channel/key boundary.** Canonical key validation and numeric binding precede the service path; the stored suffix is opaque. |
| Storage driver without signed URLs | **Preserved documented fallback.** `FlysystemStorageDriver::temporaryUrl` returns the disk URL where the disk cannot sign. Unsupported private-storage assumptions are not repaired by breaking explicitly supported public disks. The doctor continues to report this capability. |
| Poll repair only supports default space | **Fixed.** Both inspection and application bind `PollExtension` and ballots through the resolved schema space. |
| Poll repair accepts true for any positive tally or truncates fractional totals | **Fixed.** `matchesCount` compares booleans to 0/1 and preserves numeric value rather than truncating fractions. Reaction repair also detects fractional drift. |
| Poll close is available to any authorized interactor | **Preserved grant contract.** The operation requires `InteractWithExtension`, as voting does; the guide describes it. No adopted author-only rule was supplied. |
| Poll overlays sharing an id across spaces | **Confirmed bounded API.** Whole overlays are no longer merged together. The flat public map and normal history lookup remain scoped to one space; a new cross-space result shape is not a compatible cleanup. |
| Scalar vote versus one-element list retry | **Preserved receipt identity.** The idempotency fingerprint describes the submitted JSON. Normalizing before hashing would change which requests conflict; no such new equivalence was adopted. |
| Poll `"0"` becomes true under PHP `(bool)` | **Refuted.** `(bool) "0"` is false, and `PollData::fromArray` returns false. A direct PHP 8.4 invocation confirmed it. The claimed PHP bug must not motivate a change. Renderers use explicit boolean checks. |
| Missing ffprobe versus optional ffmpeg | **Confirmed capability behavior.** ffprobe is required for accepted voice-message uploads; waveform decoding is best effort. Changing doctor severity is a separate diagnostics contract, not proof that malformed media should succeed. |
| Nonfinite duration and unbounded waveform buffers | **Fixed.** Probe parsing rejects invalid/out-of-range duration. Output has a byte limit; waveform decoding has a duration/output bound and scans PCM without expanding the entire buffer into a PHP integer array. Both subprocess paths finish cleanup before returning from a limit failure; otherwise a retained callback could throw during later garbage collection. |

## Membership, messages, forum and schema

| Original subject | Disposition and evidence |
| --- | --- |
| After-commit broadcast wakeups omit pins and channel/member changes | **Fixed.** `BroadcastingPlugin::stages` registers after-commit wakeups for pin add/remove, channel update/archive/delete and member role changes. `AllPipelinesGraphTest` checks these stages and their ordering; the PostgreSQL root receipt records the test passing. |
| Direct channel type has no grants | **Fixed.** `ChannelTypePresets` registers `direct` with messaging grants. The owning `ReviewRegressionTest` opens a direct channel and sends a message; the saved SQLite, PostgreSQL and MySQL owning receipts pass that scenario. |
| Membership ignores a space policy/requested role | **Fixed in branch commits.** Add/remove/change-role/mute resolve the channel policy, and HTTP checks receive the requested role. |
| Rejoin leaves an old revision valid | **Fixed.** `transitionMembershipAdd` increments the revision when restoring a departed seat. |
| `mute(null)` clears the mute | **Fixed.** Indefinite mute stores a representable far-future value; unmute clears it. |
| Repeat hide compares an enum to a string and bumps revision | **Fixed.** `alreadyMatches` compares backed-enum values before deciding whether a mutation changed the row. |
| `closed_at` never changes or restricts forum replies | **Preserved release contract.** The forum guide identifies it as reserved metadata. This release exposes no forum close/reopen operation; channel archiving retains its own lifecycle. |
| Alias uses literal default tables instead of resolved owner tables | **Fixed.** Materialization follows owner-before-alias order and inherits the materialized owner map. Explicit incompatible storage identities still fail. |
| Model alias identity unwraps only one hop | **Fixed for chains.** `HasChatomKey::chatomSpaceId` follows the owner chain. Storage owner identity and caller-originating event space remain distinct concerns; changing event identities requires a separate contract. |
| Self-delete removes shared content | **Fixed with an appended schema step.** The message owner writes an actor-scoped `message_hides` row. Reader visibility excludes that row for that actor; other readers retain the message. The private event does not claim a new shared message revision. |
| Deleted channel still contributes to total unread | **Fixed.** Total unread requires a matching nondeleted channel and applies actor visibility. |
| Core search drops the continuation cursor | **Fixed.** The controller unwraps the scoped cursor, passes it to search, then returns the wrapped continuation and links. |
| Forum ranking subtracts a hidden/deleted opening post | **Fixed.** Ranking subtracts the opening row only when it remains in the visible aggregate. |
| Forum topic slug conflict | **Existing behavior retained.** Visible sequential collisions receive `base-2`, `base-3` and so on; the uniqueness-conflict retry uses a random suffix. `ForumTopicCrudTest` proves sequential disambiguation; it does not independently prove the concurrent race. |
| Forum search blanks stale hits without refilling | **Fixed.** Current visibility is checked and pages refill after withheld candidates rather than returning blank result rows. |
| Concurrent taxonomy edits can form a cycle | **Fixed with engine-specific serialization.** MySQL/SQLite model writes serialize their graph checks. PostgreSQL retains its existing trigger/advisory-lock order rather than adding an inverted PHP lock ahead of it. |
| Forum moderation text fits validation but not columns | **Fixed.** Hide codes and flag reasons are capped to the frozen 64/255-character columns. |
| Forum unread subtracts a moving visible ordinal | **Fixed with an appended schema step; acceptance regression added.** New marks store message id/time cursors; old rows retain the legacy fallback until explicitly marked. Acceptance reproduced a separate timezone reconstruction bug; that repair is tracked in the acceptance report. |
| PostgreSQL `"f"` is truthy in PHP | **Fixed.** Catalog proof uses an explicit true-value decoder rather than a generic bool cast. |
| PostgreSQL timestamp precision null and 6 compare equal | **Refuted as a defect.** These spellings have the same physical precision. `ColumnShapeTest` explicitly preserves the backend-default equivalence. Precision 0 remains distinguishable. |
| `dependsOn` silently skips nonliteral returns | **Fixed.** Package graph validation rejects dynamic returns. The exact `SchemaTesting::compile` replay of an already compiled dependency list is the bounded exception. |
| SQLite fixture connection omits foreign keys | **Fixed.** `TestDatabaseGuard` enables foreign-key constraints on its in-memory profile. |
| Extra trashed check needed in read-channel access | **Refuted.** `find()` already excludes a deleted channel, while receipt replay separately checks the locked tombstone. Both deny the read. |

## Client state and compatibility

| Original subject | Disposition and evidence |
| --- | --- |
| Channel index keeps only the first page | **Fixed.** The facade walks the continuation and guards against a repeated cursor. |
| Vue accepts a non-HTTP voice-message URL | **Fixed in branch commits.** Vue and React refuse unsupported URL schemes before constructing audio. |
| Pin/reaction controls start from an empty local assumption | **Fixed.** Controls seed from the store's pins and `viewer_state.own_reactions`; they also track subsequent snapshots. |
| Opening presence starts empty for an already-online channel | **Fixed in UI adapters.** Vue/React presence hooks seed from the online endpoint and replay transitions received during the read. This does not invent a server transition for every already-online member. |
| Redis publishes to a client-prefixed Echo destination | **Fixed.** Redis publication passes the destination as a Lua argument, so phpredis key-prefix settings cannot rename it. Both Redis client calling conventions are handled. |
| Body-only edit destroys nontext document nodes | **Fixed.** Document-edit handling preserves the existing message document when editing text rather than replacing unrelated nodes with a body-only payload. |
| Recovery omits extension/viewer/file state | **Fixed.** Recovery hydrates visible message views and viewer projection. Wire schema and generated TypeScript fields describe those optional additions. Withheld rows retain no private content. |
| Self-delete event is ignored or private stream is absent | **Fixed.** The facade joins the viewer's private user channel; a self event updates visibility without raising the shared revision. |
| Display callbacks use only sender id | **Preserved host callback shape.** Own-message/grouping decisions distinguish actor type; `nameFor`/`avatarFor` retain their existing argument. A typed display callback would need an additive host API. |
| Stale facade, recovery, subscription and extension responses | **Fixed in branch/acceptance repairs.** Replacement and channel-switch guards retain the current facade and pending sends. A later independent extension-response ordering regression has its own acceptance finding and test. |

## Duplication and performance claims

Package-local `StoredValue` helpers remain separate. They are not behavior-preserving aliases
of core's internal `Values`: exception details, map-key handling and Forum's `TypeError` differ,
and companions cannot import core internals. No supported caller requires a new public coercion
API. The two `ImmutableJson` implementations, Redis factories and webhook storage classes also
have distinct responsibilities despite sharing names.

The review did not establish a new production N+1 in the already batched history, search,
pins, mentions and viewer projection paths. That bounded observation is not a global performance
proof. Existing race-test overlap sleeps were retained: replacing them requires demonstrating
that the same concurrency window is exercised. New throughput or latency claims require a
measurement; schema or code inspection cannot supply one.
