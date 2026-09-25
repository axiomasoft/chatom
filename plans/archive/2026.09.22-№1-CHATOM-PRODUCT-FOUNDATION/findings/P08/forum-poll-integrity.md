# P08.2 forum and poll integrity

Forward corrections on the published schema. Historical migrations are unchanged.

## Identity

| Rule | Enforcement |
|:--|:--|
| DATA-TOPIC | `channel_id` remains the topic primary key and cascade FK to the forum panel channels table |
| DATA-POST | A forum post is the message id. `first_message_id` and `accepted_message_id` gain FKs to the forum messages table on PostgreSQL and MySQL |
| DATA-ACTOR | `accepted_by_member_id` still stores the Chatable key. A membership-row id whose `user_id` differs is rejected inside the locked accept transaction |
| DATA-PANEL | One `chatom_forum_topics` set per connection, owned by `config('forum.panel')`. A second dedicated panel that claims that name on the same connection fails closed. A distinct connection may reuse the name |
| DATA-SLUG | Slug uniqueness stays the unique constraint of the owning table |

## Transitions

Accept, forum vote, and poll vote/close lock the parent row in the owning transaction, then recompute. Vote aggregates are rewritten from ballot rows. A closed poll rejects a later vote. Repeating a forum vote with the same desired value is unchanged; `0` explicitly clears it. Taxonomy `saving` rejects a self-parent and a cycle. PostgreSQL category/tag parent triggers take a transaction-scoped advisory lock and recursively reject a cycle even when two sessions change different parent rows concurrently. Tag-rule `min_count` / `max_count` must be non-negative and ordered.

PostgreSQL also checks parent inequality, rule bounds, `forum_mode`, vote values in `{-1, 1}`, and a non-empty poll option id. SQLite keeps those checks in the model layer. MySQL is not a declared support profile.

The shared `chatom_poll_extensions` table carries a `panel` discriminator. Its historical PostgreSQL FK to default `chatom_messages` prevented a valid poll message on the dedicated `forum_messages` table. The forward poll integrity migration drops only that cross-panel FK; the write path checks the owning panel's message, while `chatom_poll_votes.poll_instance_id` remains FK-bound to the poll instance. Restoring a default-only FK after forum poll rows exist is not a safe `down()` and is not promised as recovery. `ViewerProjectionReadPathTest` exercises forum poll write/read on PostgreSQL.

## Ranking

`hot_rank_key` and `top_rank_key` are the cursor columns. Each is `ForumRankKey::fromFloat`, a fixed-width decimal of score + bias. The hot/top feed orders by that key plus `channel_id`. The default feed is live: a later page can observe a score that changed after the previous page. Snapshot mode is not the default. The cursor parameter repeats the returned `hot_rank_key` bytes.

## JSON

No published `json` column was rewritten to `jsonb`.
