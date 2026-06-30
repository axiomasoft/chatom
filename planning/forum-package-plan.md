# chatom forum package — build-ready plan (`chatom/forum`)

Research basis: `planning/research/forum.md` (Flarum-first teardown, Discourse/Lemmy/Reddit lessons, ranking formulas, taxonomy, moderation, SEO; Perplexity-cited). This doc applies the owner's locked decisions and is the build spec for Phase 1.

## Locked decisions
- **Threading: flat-first.** OP = first message (`sequence_no`/post_number = 1); replies ordered by sequence; optional "reply-to X" via existing `parent_id`. Nested tree mode is **deferred** (slice 10, gated).
- **Core changes: minimal.** Only generic fields go to core (below). Forum semantics = package tables keyed by channel/message id. Hot `messages` table stays narrow.
- **Tier: lean v1.** Explicit RBAC + thin trust band; PostgreSQL FTS only; no federation, no auto-promotion, no external search engine.
- **Votes = dedicated table** (`forum_message_votes`), one-per-user, audited — not two reserved emoji reactions.

## Package shape
```
packages/forum/                     composer: chatom/forum · namespace Chatom\Forum\
  composer.json                     require axioma-studio/chatom:* + illuminate/*
  src/ForumServiceProvider.php       register forum_topic ChannelType, migrations, routes, config, commands
  src/ … (Channels/Topics, Taxonomy, Votes, Ranking, Moderation, ReadState, Subscriptions, Search, Http)
  database/migrations/
  config/forum.php
  routes/api.php
  tests/  (mirrors via root tests harness)
clients/forum/                      @chatom/forum (Vue-first): topic list, topic view, composer, vote, taxonomy nav
```
Wire into root `composer.json`: add `"chatom/forum": "*"` to `require` and a `"chatom/forum": "0.1.0"` entry under `repositories[0].options.versions`. ServiceProvider auto-discovered via `extra.laravel.providers` (mirror `chatom/poll`).

## Core changes (the ONLY edits to `packages/core`)
1. `channels.title` — nullable string (universal: group names, support subjects, forum titles). Add via core migration; expose on Channel model + Resource.
2. `channels.locked_at` — nullable timestamp (generic coarse write-lock; timestamp keeps event time).
3. `messages.status` — ensure the enum/states include a `hidden` (and/or `pending`) value usable as the pipeline moderation gate + a partial-index-friendly `visible` default. Confirm current `MessageStatus`/model-states; extend minimally.
All three pass the boundary test (universal, >80% use, on render path, avoids awkward joins). **Nothing else touches core.** `messages.depth` stays out (nested mode deferred and package-only if ever shipped).

## Forum tables (package, lean v1)
```
forum_topics(channel_id PK→channels, slug UNIQUE, first_message_id, accepted_message_id NULL,
             accepted_at NULL, accepted_by_member_id NULL, forum_mode ENUM[flat,flat_with_reply_refs] DEFAULT flat,
             sort_mode ENUM, view_count INT DEFAULT 0, pinned_at NULL, closed_at NULL,
             category_id→forum_categories NULL, hot_score DOUBLE, top_score DOUBLE, needs_rerank BOOL,
             score_updated_at, seo_meta JSONB NULL, timestamps)
forum_categories(id, parent_id NULL, slug UNIQUE, title, position, config JSONB NULL, timestamps)
forum_tags(id, parent_id NULL, slug UNIQUE, title, type ENUM[facet,topic_type,pseudo_category,workflow,audience], is_restricted BOOL)
forum_tag_groups(id, name, parent_tag_id NULL)         forum_tag_group_members(tag_group_id, tag_id)
forum_topic_tags(channel_id, tag_id)                   PK(channel_id, tag_id)
forum_category_tag_rules(category_id, tag_group_id, required BOOL, min_count, max_count, exclusive BOOL, display_order)
forum_message_votes(message_id, member_id, vote SMALLINT)               PK(message_id, member_id)
forum_message_vote_stats(message_id PK, up_count, down_count, score, wilson, controversy, last_vote_at, needs_rerank)
forum_message_revisions(id, message_id, editor_id, body_before JSONB, body_after JSONB, created_at)   -- append-only
forum_moderation(id, message_id, status, reason_code, note, actor_id, prev_state, new_state, rule_fired, created_at)
forum_flags(id, message_id, flagger_member_id, reason, created_at, resolved_at NULL)
forum_member_trust(member_id PK, level SMALLINT, posts_read, replies, likes_received, last_recalc_at)  -- thin band, NOT auto-promotion
forum_topic_user_state(member_id, channel_id, last_seen_post_number, last_read_at, notification_level)  PK(member_id,channel_id)
forum_subscriptions(id, member_id, target_type ENUM[topic,category,tag], target_id, level ENUM[muted,normal,tracking,watching])
forum_topic_daily_stats(channel_id, day, views, posts, likes, op_likes)   PK(channel_id, day)
```
PG hot-table rules: index `(channel_id, sequence_no)` and `(channel_id, created_at DESC, id DESC)`; partial index `WHERE status='visible'`; forum feature indexes live on package tables (`forum_topics(hot_score DESC) WHERE deleted_at IS NULL`, `(category_id, hot_score DESC)`, comments `(parent_message_id, wilson DESC)`).

## ChannelType + mapping
Register ChannelType `forum_topic` in the config registry with typed MemberRole×ChannelAction grants (view/create/reply/edit_own/delete_own/moderate/manage_tags/accept_answer). channel = topic; message = post; OP pointed to by `forum_topics.first_message_id`. Topic metadata in `forum_topics` (1:1), never new hot columns beyond the 3 core ones.

## API (REST, cursor pagination, Resource projections)
- `GET /forum/topics?category=&tag=&sort=hot|top|latest|new&cursor=`
- `POST /forum/topics` → one tx: channel(type forum_topic) + forum_topics + first message + Outbox event
- `GET /forum/topics/{slug}?cursor=` → topic + posts (flat); merges per-viewer `viewer_state` (vote/read) via projection hook
- `POST /forum/messages/{id}/vote {value:+1|-1}` → upsert vote, sync counter bump, mark `needs_rerank`, return per-viewer projection
- `POST /forum/topics/{slug}/accept {message_id}` (RBAC-gated)
- `POST /forum/messages/{id}/flag`; moderation queue endpoints
- `POST /forum/topics/{slug}/read {post_number}`

## Ranking (lean: stored scores, lazy recompute — never re-sort per vote)
- **Feed hot** (Reddit-variant): `quality = (up−down) + 0.6·emoji_weight_sum + 1.2·ln(1+reply_count) + (accepted?2:0)`; `hot = sign(quality)·log10(max(|quality|,1)) + (epoch(created_at)−1134028003)/45000`.
- **Comment best**: Wilson 80% lower bound (z=1.281551565545) + small accepted-answer bonus.
- **Top (period)**: Discourse formula over `forum_topic_daily_stats` rollups (7/30/365d), tie-break bumped_at.
- **Recompute**: on vote → sync counter bump + set `needs_rerank`; queued worker recomputes dirty rows (`FOR UPDATE SKIP LOCKED`) every few seconds; time-bucketed decay sweep.

## Taxonomy (category-first security)
Categories = security/IA boundary (view/create/reply/edit_own/moderate/manage_tags ACL). Tags = cross-cutting facets/workflow; **tags never change visibility** (a private tag must compile to an explicit ACL scope, not ad-hoc). Evaluation order: category baseline → tag constraints → trust-state restrictions → message accept.

## Moderation (3 layers, reuse core primitives)
RBAC (capabilities) + thin trust band (`forum_member_trust` narrows/expands RBAC) + the existing message pipeline as publish gate. Pipes (each returns ACCEPT/REJECT/QUEUE_FOR_APPROVAL/PUBLISH_SHADOW/SOFT_DELETE/REQUIRE_EDIT + reason): Auth → AccountState → ChannelPermission(RBAC) → RateLimit → ContentLimits(links/images/mentions caps for new users) → LinkAndMediaPolicy → SpamClassifier(heuristic; Akismet opt-in) → ApprovalPolicy(first N posts) → Persistence → ModerationEvent(audit). Soft-delete = default mod action; shadow-ban = specialized. (Auto-promotion thresholds deferred.)

## Notifications / read-tracking / search / SEO (reuse contracts)
- Subscriptions with explicit levels; immutable notification rows with dedupe key; Mention table = one producer; deliver via Outbox+worker → BroadcastDriver / PushDriver / email digest / webhooks.
- Read-tracking is forum-specific (high-watermark `last_seen_post_number` + new-since), distinct from chat's `last_read` pointer.
- Search = PostgreSQL FTS (tsvector weighted + pg_trgm) SearchDriver impl; materialized `search_document` fed async from Outbox; SQL faceting. (Meili/Manticore deferred behind the driver.)
- SEO = canonical `/t/{topic-id}-{slug}` (301 to current slug); HTML-first SSR topic/category pages; `DiscussionForumPosting` JSON-LD (`QAPage` only on true Q&A); sitemaps; noindex faceted permutations.

## Slices (each shippable + review-gated)
0. **Scaffold** `packages/forum` (composer, ServiceProvider, config, routes, test harness, root wiring) + the 3 minimal core migrations.
1. **forum_topic type + `forum_topics` 1:1 + create topic (tx+Outbox) + GET topic/posts (flat, cursor).**
2. **Taxonomy** (categories+tags+topic_tags+category_tag_rules) + category-first ACL + filtered topic list.
3. **Votes** (`forum_message_votes`+`vote_stats`+sync counters) + per-viewer `myVote` (reuses projection hook from Phase 3 slice 1) + Wilson comment-best.
4. **Ranking** (hot/top + `daily_stats` rollup + dirty-flag queued recompute + bucket sweep); feed sort hot/top/latest/new.
5. **Accepted answer** (`accepted_message_id`, RBAC accept, answer-first ordering).
6. **Read-tracking + subscriptions + notifications** (watch levels, unread/new-since, digest job via Outbox/BroadcastDriver/Mention).
7. **Moderation** (pipeline pipes + flags queue + `forum_moderation` audit + thin trust bands).
8. **Search** (PG-FTS SearchDriver impl + `search_document` projection + faceting).
9. **SEO/SSR** topic + category pages + canonical URLs + JSON-LD + sitemaps (frontend-heavy).
10. **(Deferred) nested mode** — `depth` (package-only) + closure/ltree path + tree render. Gated; only if product needs it.

## Risks & mitigations (carry into review gate)
- Hot `messages` bloat → side tables; resist "just one column".
- Votes-as-emoji → dedicated vote table.
- Re-sort storms → dirty-flag + queued partial recompute.
- Tags as leaky second ACL → category-first; tags never change visibility.
- JS-only topic pages → SEO loss → HTML-first SSR.
- Forum semantics leaking into core → forum is a package; core gains only the `forum_topic` registration hook + 3 generic columns.
