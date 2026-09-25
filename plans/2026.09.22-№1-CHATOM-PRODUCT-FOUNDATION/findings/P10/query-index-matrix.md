# P10.2 query / index matrix

Measured on `DS-CI-CORE` (see `performance-evidence.md`). Query owner is the repository or batched read hook, not a Resource. SQLite traces are query-count only. PostgreSQL plans are `EXPLAIN (ANALYZE false, BUFFERS, FORMAT JSON)` on a disposable `chatom_test`.

## Dataset

| Axis | Cardinality |
|:--|--:|
| Actor memberships (channel list) | 40 + hot + roster |
| Messages in hot channel | 120 |
| Active members in roster channel | 80 + owner |
| Forum topics / search docs | 40 |
| Pins in hot channel | 12 |
| Due outbox rows | 40 |
| Page size | 20 |

## QRY-*

| ID | Owner | SQL shape | Indexes used (PG) | Query count (page) | Bound | Replica-safe |
|:--|:--|:--|:--|:--|:--|:--|
| QRY-HISTORY-FIRST | `EloquentMessageRepository::getHistory` | `channel_id` + status filter, `ORDER BY position DESC, id DESC` keyset | messages `(channel_id, position)` unique → Index Scan; Incremental Sort for id tie-break | ≤ 3 (messages + optional attachments eager) | page size; not channel depth | yes |
| QRY-HISTORY-DEEP | same + cursor | same keyset, second page | same | ≤ 2× first-page count | cursor, not offset | yes |
| QRY-CHANNEL-LIST | `EloquentChannelRepository::paginateForUser` | `EXISTS` on members `(user_id, left_at IS NULL)` matching `channels.id` | members `(user_id, left_at)` Index Scan; channels may Seq Scan at this cardinality | ≤ 2 | pagination limit, not membership count | yes |
| QRY-UNREAD | `EloquentChannelRepository::totalUnreadForUser` | one join members↔messages, count after watermark | Nested Loop + Index Scan on both sides | 1 | independent of membership count and message volume | yes |
| QRY-MEMBERSHIP | `EloquentChannelRepository::paginateMembers` | `channel_id` + `left_at IS NULL` ordered by id | `chatom_members_roster_idx` `(channel_id, id)` (Index / Index Only) | ≤ 2 | pagination limit, not roster size | yes |
| QRY-EXT-VIEWER | `ViewerProjection::forPage` | one own-reactions `whereIn` + one query per distinct stateful kind + one `memberOf` | reactions unique `(message_id, user_id, emoji)` | flat vs page size (≤ 6 on DS-CI-CORE) | page size × kinds, not messages in channel | yes |
| QRY-REACTION | `EloquentReactionRepository::ownReactionsForViewer` | `whereIn(message_id)` + `user_id` | unique prefix `(message_id, user_id)` | 1 | page id set | yes |
| QRY-PIN | `EloquentPinRepository::paginateForChannel` | `channel_id` order `pinned_at, id` + `with('message')` | pins unique `(channel_id, message_id)` | ≤ 3 | page size | yes |
| QRY-FORUM-FEED | `ForumTopicReadRepository::list(Hot)` | `ORDER BY hot_rank_key DESC, channel_id DESC` + `with('tags')` | `chatom_forum_topics_hot_key_idx` | ≤ 3 | page size | yes |
| QRY-FORUM-SEARCH | `ForumSearchReadRepository::paginate` | term match + visibility join, cursor `(created_at, message_id)` | `chatom_forum_search_recent_idx`; PG FTS GIN when term uses `search_vector` | ≤ 3 | page size | yes (index freshness is P08) |
| QRY-POLL-VIEWER | `PollHandler::projectForViewer` | one join votes↔instances for the page pairs | votes `(poll_instance_id, option_id)` + instance unique | 1 | page instances, not ballots globally | yes |
| QRY-OUTBOX-DUE | due-row claim read (delivery relay) | `status IN (pending, open) AND available_at <= now() ORDER BY available_at` + `FOR UPDATE SKIP LOCKED` on PG | `(status, available_at)` | 1 | claim limit | no — claim is a primary write |
| QRY-ID-STRATEGY | history + list on the suite strategy | same statements; key type is `chatom.ids.default` | PK/FK type follows strategy | same counts | strategy ∈ {uuid7, ulid, bigint}; this stand is uuid7. Other strategies: P09 upgrade cells, not a second laptop SLO | yes |
| QRY-JSON-FILTER | none | no `whereJsonContains` / `@>` on query owners | n/a | n/a | absence recorded; extra_data is payload, not a filter | n/a |

## Index changes applied

| Table | Index | Why |
|:--|:--|:--|
| `{panel}_members` | `{table}_roster_idx` `(channel_id, id)` | QRY-MEMBERSHIP plan sorted after a `(channel_id, user_id)` unique lookup. Follow-up migration `2026_09_25_100000_add_members_roster_index.php` for existing default-panel installs |

No JSONB conversion. No partitioning. No partial `deleted_at` index (LOAD-14 remains deferred).

## CH-107

`paginateForUser` / `getForUser` no longer `pluck('channel_id')` then `whereIn`. Roster HTTP is not required: `paginateMembers` is the bounded query owner. `activeMembers` / `notifiableMemberIds` remain in-memory collections for presence and push fan-out; they are not the membership page.
