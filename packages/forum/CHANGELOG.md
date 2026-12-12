# Changelog

## [1.0.0] - Unreleased

- Add append-only V2 composite indexes (`2026_12_12_000418_add_high_scale_forum_indexes`), cap search visibility refill rounds, enforce string length bounds on `SearchRequest` facets and `sort`, skip redundant dirty marks and forward-read unread counts, batch `ForumRankingReadRepository::lockDirtyChunk()` and `settleDeletedTopics()`, and discard stale out-of-order responses in Vue `useForumSearch` and `useForumVote`.

- Resolve topic, moderation and search pages from the supplied cursor only. Keep rank keys stable when the process locale uses a decimal comma.

- Track unread posts with durable message/time cursors, decoding persisted watermarks in UTC. Preserve visible reply counts when the opening post is withheld, reject overlong moderation reasons, and serialize taxonomy parent changes.

- Keep flag queues and subscription listings type-correct on PostgreSQL by passing Forum topic channel keys to the core visibility predicates. Polymorphic subscription targets remain text; existing schema, route and wire identities are unchanged.

- Projection inspection now detects corrupted vote counts, Wilson score and vote time even when the net score matches, and checks every stored search document field against authoritative post/topic data. Repair restores those fields and repeated application preserves business event/delivery identities.

- Declare the owned `chatom.forum.api` HTTP group and its dependency on `EndpointGroups::CORE_API`. New `chatom-forum.http.profile=standard-ui` preserves defaults and rejects missing core adapters; explicitly select `headless` for protected host-owned post/read adapters with core HTTP disabled. Forum operations remain available when its HTTP group is disabled. `CONFIG_SECTIONS` adds the HTTP profile section; route names, URI and middleware stay unchanged.

- Migrate compiler registrations to explicit identities, including outbox consumer `chatom.forum.flag-audit`. Preserve one durable audit intent, configurable space IDs, projection codes, commands and events across cold/cache registration.

- Correct the audit matrix: `forum.record-audit` commits a local audit intent in Record. Cross-database destination rows stay eventual and retryable; they are not an unrecovered after-commit copy.

- Move existing moderation audit to Record. Register `ForumFlagAuditConsumer` through the current class-only outbox SPI (`chatom.forum.flag-audit`): fresh/reopened/resolved flag facts capture authenticated actor and sanitized identifiers in the original transaction. Replay deduplicates; missing actor/scope or changed-content replay fails. Disabled audit creates no obligation; historical system audit survives later moderator revocation. No private reason/note/body, recipient snapshot or outbound transport is added.

- Move the existing `forum.project-search` stage into Project on the owning connection: a local search failure now rolls back its post. Send/edit/delete, local search and dirty ranking markers commit together. Send/vote leave expensive reranking to the scheduled command; hide/restore/delete retain their existing privacy rescoring, with a durable dirty marker if delete rescoring fails. The old delete after-commit stage ID remains a no-op.
- Opt-in external search stages `core.search` before commit. Append schema step `2026_10_27_000416_create_search_projection_state` retains per-destination source sequence/tombstones without a message FK. Votes and accepted-answer switches advance that sequence even when message revision does not change. Repair uses authoritative locked owner snapshots, suppresses hidden/private bodies and reuses an unchanged projection version instead of generating new delivery debt. Database reads still use ForumSearch independently of the core SearchDriver.

- Publish ten versioned chatom.forum.* integration facts with exact unsuffixed v1 wire/outbox/subscription keys and package-owned schemas. Record stages persist facts and explicit subscriber deliveries atomically. Public topic/answer/vote/hide/restore data is metadata only; flag facts require current moderator grants and subscription/read facts select only the originating actor. Private facts have no default UI transport; generic broadcasts/webhooks exclude them.
- Repeated accepted pointers, unchanged subscription levels, nonadvancing read watermarks and unchanged open flags create no new facts; reopened flags carry reopened=true. Receipt replay skips Record. Restore preserves an originally pending status without publishing a shared event. Existing operation IDs, HTTP shapes, legacy core events and audit behavior remain; later required effect migrations are separate. See resources/contracts/events/README.md for producers, payloads, audiences, revisions and consumers.

- Add HTTP-independent `ForumTopicReader`, `ForumFeedReader` and `ForumSearch` Call SPI, validated criteria, feed/search order enums and immutable topic/viewer/search views. Host and fake consumers exercise all three ports; HTTP shares their authorization, filters and scoped cursor path while retaining its existing resource fields. Missing and inaccessible topics both return null (HTTP 404); unknown facets return an empty page. Stale search documents without a topic are excluded, and snippets/authors use current message snapshots.
- Public limits are 1..min(100, configured maximum), default 20. PostgreSQL relevance honors the requested top-N, orders rank/date/message ID descending, has no continuation, and rejects a supplied cursor with `invalid_cursor`. Other drivers retain recent cursor fallback. Recent search remains the complete traversal path. The earlier limit=1 PostgreSQL regression incorrectly expected all three matches; it now proves limits 1/2/3 and both scope mismatch and correctly scoped relevance-cursor rejection.

- Settle explicitly dirty topics with soft-deleted channels through core maintenance locks before topic locks. Reranking clears their dirty marks atomically without rewriting stored scores, keys or score timestamps; live topics still use CurrentLocked aggregates. Deleted topics do not count as rescored. Missing channel rows fail explicitly; bounded discovery and `--chunk=1` traversal include tombstone candidates.

- Forum controllers, history, search, pointer masking, read state and ranking consume core owner ports. Runtime foreign ORM/relations and raw core-table reads have been removed; space model bindings remain host customization SPI. Search snippets use current visible content and solved state is viewer-aware.
- Feed/search/history cursors now bind viewer, storage, endpoint, sort and normalized filters. Signed legacy cursors lacking those bindings return `CURSOR_SCOPE_UPGRADE` and require restarting pagination. HMAC protects integrity, not confidentiality; seek values are readable. Feed order and tie-breaks are unchanged, and concurrent ranking changes retain live keyset semantics.
- Rerank discovery is nonlocking. Each bounded transaction obtains sorted channel locks before locking/rechecking topics and reading current aggregates. Competing rerankers may select the same candidates and recheck after waiting; the command no longer promises SKIP LOCKED throughput or an empty queue from an empty recheck. `--chunk` and its default 200 remain; values above 500 use multiple bounded transactions. Rank-key repair uses the same channel-first order and still restores keys from stored scores.
- Operation rescoring reuses existing handles via `fromOperation`. Delete rescoring runs in a recoverable savepoint before commit; failure preserves the synchronous dirty mark and the delete, so the rerank sweep can recover. Moderation rescoring remains atomic with its status transition.

- Post operations acquire core channel/seat/message handles before owner writes. Hide/restore use `MessageTransitionsV2`, preserve revision guards and record core intents with Forum moderation rows atomically. The internal `ModeratedPost` fact carries an immutable snapshot; HTTP responses keep their existing view shape. Archived channels reject moderation writes through the new write authorization contract; flagging and read access remain available.
- Send projections consume immutable `PersistedMessage` instead of the deprecated model-backed `SentMessage`.

- Remaining after-commit stages declare `Effects::Dispatch` explicitly instead of legacy `External`; search now uses `Effects::Db` in Project as described above. Existing stage IDs and wire formats remain.
- Версия пакета управляется независимо; Composer и npm используют одну версию, тег монорепозитория — `forum/vX.Y.Z`. Проверки совместимости используют предыдущий тег этого пакета.

- The internal schema binding uses the application contract from `illuminate/contracts`; the package no longer requires `laravel/framework` directly.

- The standalone `@axiomasoft/chatom-forum` npm package provides the headless client, `/vue` adapter and `/vue/style.css`, with `@axiomasoft/chatom` as its peer dependency.

- Extracted from axiomasoft/chatom. Install with `composer require axiomasoft/chatom-forum`; the forum space keeps its identities, tables, routes, commands and wire format.
- The provider registers the plugin with `Plugins::add()`: installing the package registers it, and the host no longer lists it in the removed `modules` config key. Switch it off with `extra.laravel.dont-discover` or `chatom.plugins.disabled`; its tables stay and report as `unregistered`.
