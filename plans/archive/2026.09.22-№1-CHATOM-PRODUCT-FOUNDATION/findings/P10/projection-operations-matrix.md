# Projection, query, and repair matrix

D25 owners for derived state, statements P10.2 must measure, and operator repair. Sources are P05 `PROJ-*`, P08 DATA-* / DATA-RANK / DATA-POLL, and P06 attempt rows. Repair never treats a projection as the source of truth.

## Projections

| ID | Projection | Source of truth | Writer | Transaction | Dedup | Freshness | Repair authority | Forbidden |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| PRJ-POSITION | `messages.position`, `position_source` | Channel counter allocation on send | `message.send` | same as insert | `(channel_id, position)` | committed with the message | none: verify only | Renumber, relabel `backfill` as `commit` |
| PRJ-REVISION | `messages.revision` | The message row | insert and winning CAS | same as that mutation | CAS predicate | committed | none: verify only | Bump revision to hide conflict |
| PRJ-UNREAD | `unread_count` and unread query | Commit positions after the private mark, plus visibility | mark or send when a counter is written; else query | mark/send transaction if written | one mark per viewer per channel | committed | Recompute from positions + mark | Write or move the mark |
| PRJ-PUBLIC-READ | Public read receipt | The viewer's mark | `read.mark` | same transaction | one mark | committed | Rebuild display from the mark row | Invent a second watermark |
| PRJ-REACTION | `messages.reaction_summary` | `chatom_reactions` rows | reaction add/remove | same transaction | reaction natural key | committed | Group rows by emoji | Keep an orphan summary |
| PRJ-MEMBER-COUNT | `channels.member_count` | Memberships with `left_at` null | membership add/remove/rejoin | same transaction | one active seat | committed | Count active seats | Count left seats |
| PRJ-ACTIVITY | `last_message_id`, `last_message_at` | Greatest remaining commit position | send or delete | same transaction | not a history key | committed, then mutable | Rebuild from max remaining position | Treat as history order (D10) |
| PRJ-FORUM-VOTE | `chatom_forum_message_vote_stats` | `chatom_forum_message_vote` rows | forum vote | same transaction | one stat row per message | committed | Recompute from ballots | Toggle-by-summary |
| PRJ-FORUM-RANK | `hot_rank_key`, `top_rank_key` | Topic scores written by ranking | ranking writer | ranking transaction | channel id tie-break | live; later page may see a new score | Recompute keys from scores via `ForumRankKey` | Treat as history; float re-encode as cursor |
| PRJ-FORUM-SEARCH | `chatom_forum_search_document` | Forum post message + facets | search indexer | declared indexer transaction | `message_id` | committed then indexer freshness | Rebuild document from the post | Use the document as the post |
| PRJ-POLL-TALLY | Poll option counts / viewer tally | `chatom_poll_votes` | poll vote | same transaction | ballot natural key | committed | Recompute from ballots | Persist tally without ballots |
| PRJ-RECEIPT | Receipt row | The receipt is the source | command transaction | panel connection | D19 key | committed | none | Delete via prune; rebuild from a response cache |
| PRJ-ATTEMPT | Delivery attempt | The attempt is the source | fan-out + sweep | panel/delivery connection | `event_id` × destination revision | pending/leased/terminal | none as projection rebuild | Second identity; redrive of leased rows |

`PRJ-POSITION`, `PRJ-REVISION`, `PRJ-RECEIPT`, and `PRJ-ATTEMPT` are listed so repair tooling cannot “fix” them. Doctor may checksum them. Apply must refuse.

Forum topic sidecar identity is the channel id (DATA-TOPIC). A missing sidecar is rebuilt only from the channel row, not from rank keys.

## Queries

P10.2 records SQL, binds, owner, caller, cardinality, plan, index, query count, environment, and seed for each row. Resources do no I/O.

| ID | Statement intent | Owner package | Caller | Cardinality axes | Replica-safe | Contention | Archive / obligation |
|:--|:--|:--|:--|:--|:--|:--|:--|
| QRY-HISTORY-FIRST | First history page by `position` | engine | HTTP/PHP history | page size, channel size class | yes | inserts at the boundary | LOAD-04, LG-04/05, CH-305 |
| QRY-HISTORY-DEEP | Keyset continuation | engine | seek cursor | depth, page size | yes | background send | LOAD-05, LG-06/07 |
| QRY-CHANNEL-LIST | Actor channels ordered by activity | engine | channel index | memberships per actor | yes | activity updates | LOAD-06, LG-08/09 |
| QRY-UNREAD | Unread badges for that list | engine | same | memberships, messages per channel | yes | send while listing | LOAD-08, CH-107 |
| QRY-MEMBERSHIP | Roster / membership page | engine | members index | members per channel | yes | add/remove | CH-107 |
| QRY-EXT-VIEWER | Batch extension + viewer state for a page | engine + companion | history resource | page size, extension kinds | yes | none required | A15 |
| QRY-REACTION | Reaction rows or summary read | engine | message resource | reactions per message | yes | reaction races are P05 | PRJ-REACTION |
| QRY-PIN | Pin list for a channel | engine | pins index | pins per channel | yes | pin races are P05 | P05 pins |
| QRY-FORUM-FEED | Hot/top ordered by rank key + `channel_id` | forum | forum feed | feed page, topic count | yes | live score changes | DATA-RANK, A13 |
| QRY-FORUM-SEARCH | Forum search document query | forum | forum search | term, facets | yes | indexer lag is freshness, not history | PRJ-FORUM-SEARCH |
| QRY-POLL-VIEWER | Poll tally for a message | poll | poll renderer | options, ballots | yes | same-option revote is P08 | PRJ-POLL-TALLY |
| QRY-OUTBOX-DUE | Due attempt claim set | delivery (actual: engine until extraction) | sweep | due rows, lease | claim is a write; the count read is replica-unsafe | SKIP LOCKED is not order (P06) | LOAD-10 |
| QRY-ID-STRATEGY | History+send on each ID strategy | engine | OPS-SEND + QRY-HISTORY-* | strategy ∈ {uuid7, ulid, bigint} | yes | same as those paths | LOAD-07 |
| QRY-JSON-FILTER | Any JSON containment/filter that would tempt JSONB | owning package | named caller | documented filter | yes | n/a | CH-208, D16. If none exists, P10.2 records absence rather than converting columns |

Replica-safe means the statement does not read a row written in the same application transaction (amended LOAD-18). `QRY-OUTBOX-DUE` claim is a write on the primary.

## Repair and recovery actions

| ID | Action | Reads | Writes | Dry-run | Resume | Concurrency | Audit |
|:--|:--|:--|:--|:--|:--|:--|:--|
| REC-DRY-RUN | Build a manifest | sources + projections | nothing | this is the action | n/a | n/a | AUD-REPAIR outcome `dry-run` |
| REC-PROJ-REBUILD | Apply one `PRJ-*` that allows repair | declared source | only that projection, scoped | required first | checkpoint of last repaired pk | refuse if the source row changed after the manifest unless the projection defines catch-up | AUD-REPAIR |
| REC-DLQ-REDRIVE | Replay named `dead` attempts | attempt + current endpoint policy + current audience | attempt transition only, same identity | required manifest of identities | per identity | two operators: one wins CAS; the other sees already-terminal | AUD-REDRIVE |
| REC-RESTORE | Restore backup onto a disposable DB and prove catch-up | backup + forward migrations | disposable only in P10.4 | inventory first | forward recovery | n/a | operator log; no production cutover |

Redrive rules (D21): current rights at send time; `suppressed` stays terminal with reason; bytes already sent are not recalled; no new `event_id`; leased rows are not redriven; prune still must not delete active leased work.

## A06 coverage

| A06 surface | Matrix IDs |
|:--|:--|
| Channel last-message | PRJ-ACTIVITY |
| Member count | PRJ-MEMBER-COUNT |
| Reaction summary | PRJ-REACTION |
| Ranking | PRJ-FORUM-RANK, QRY-FORUM-FEED |
| Unread | PRJ-UNREAD, QRY-UNREAD |
| Repair | REC-* |

## What P10.2–P10.4 must not reopen

- Which projections are rebuildable.
- Position, revision, receipt, and attempt as non-rebuildable sources.
- Query owner package vs D24 table owners.
- Replica-safe vs claim writes.
- Redrive identity and suppression.
