# Forum dossier — chatom (questions 1-7)

Research date: 2026-06-30. Engine: Perplexity (deep on Q1, Q4; advanced web+social on Q2,Q3,Q5,Q6,Q7).
Project frame: chatom = Laravel open-core chat package. channel=conversation, message=post (ProseMirror/TipTap JSON body + derived plaintext), typed extension nodes (+ typed child tables), per-channel RBAC (MemberRole x ChannelAction grants in ChannelType registry), message pipeline of pipes that can reject, transactional Outbox + webhooks (HMAC/retry/DLQ), BroadcastDriver, SearchDriver/StorageDriver/PushDriver contracts, cursor-only pagination, Mention table, Reaction table. FORUM = downstream monorepo package on top of core, Vue-first.

---

## Executive summary

1. **Build the forum as a thin package over a generic chat core.** Flarum and Discourse both converge on: keep core entities universal and extensible, push forum semantics (taxonomy, ranking, Q&A, moderation workflow, SEO) into package-owned tables keyed by channel/message id. chatom already has the right primitives (channel/message/thread columns, extension framework, pipeline, RBAC registry, Outbox). The forum is overwhelmingly additive — a handful of *generic* core enhancements + several forum-only tables.
2. **Flarum is the closest architectural model**: discussions+posts where the OP is simply the first post (first_post_id pointer), discussion-level aggregates cached on the discussion row, tags as relational taxonomy, an extender system that lets packages add models/relations/migrations/serializers/permissions declaratively (= chatom's ChannelType registry + extension framework + per-panel overrides). Borrow Flarum's entity boundaries and projection/serializer split; avoid Mithril (chatom is Vue-first) and Flarum's over-coupling of UI to a thin thread model.
3. **Map: channel = topic/discussion, message = post, OP = first message (sequence_no=1).** Use flat-first canonical ordering (sequence_no), with parent_id/thread_root_id as *optional* contextual reply-refs. Only enable deep nested rendering per-channel (forum_mode flag) and add closure/path table lazily if deep trees become a real product need. Do NOT copy Reddit-style mandatory recursive trees.
4. **Ranking = four separate stored scores, never one universal score, recomputed lazily** (dirty-flag + queue + time-bucketed sweep), never re-sorting on every vote. Reddit-hot for the default feed, Wilson lower-bound for comment "best", Discourse-period-score over daily rollups for "top", accepted-answer as a modest secondary boost. All score columns live on forum package tables, not on the hot messages table.
5. **Keep the messages table narrow.** Mutable aggregates (view_count, vote score, reply_count-as-rank-input), edit history, vote rows, moderation workflow → side tables. Only coarse, universal lifecycle fields (title/locked) belong in core. This is the single most important performance decision (PG heap/index bloat on the hot append-heavy table).
6. **Moderation = 3 layers reusing chatom primitives**: RBAC (MemberRole x ChannelAction) for capabilities, a risk-state on the member (trust band) that narrows/expands RBAC, and the existing message pipeline as the publish gate (each pipe returns ACCEPT / REJECT / QUEUE_FOR_APPROVAL / PUBLISH_SHADOW / REQUIRE_EDIT). Notifications/search/SEO reuse Mention table, Outbox+webhooks, BroadcastDriver, SearchDriver, cursor pagination directly.

---

## Analog teardown (Flarum first & deepest)

### Flarum (deepest — the reference)
- **Data model.** `discussions` (thread container): title, slug, comment_count, participant_count, **first_post_id**, last_post_id, last_post_number, last_posted_at. `posts` (ordered items in a discussion; OP is just the first post — *no separate OP entity/type*). `users` ∈ `groups`. `tags` classify **discussions, not posts**. Discussion-level aggregates are cached on the discussion row (comment_count, viewCount, last_post_*).
- **Backend models tied to DB schema; frontend models tied to JSON:API serializers** (not tables). Frontend keeps a local store cache, fetches via JSON:API, wraps as model objects → modularity. *This serializer/store split is the key lesson: transport views are projections, not the only source of truth.*
- **Extender system (`extend.php`)** = the standout feature. Declarative registration in PHP: extenders for models (defaults, casts, hasOne/belongsTo/hasMany/belongsToMany/custom relations), migrations, permissions, serializers, frontend store. Platform *expects* schema/relation growth as normal. No monkey-patching core. → This is exactly chatom's ChannelType registry + extension framework + per-panel overrides philosophy.
- **best-answer** is an *extension* (FoF Best Answer), not core: marks one post per discussion as best, optionally per-tag, highlights it. → accepted-answer is forum-package metadata.
- **Strengths**: clean entity split; great extension ergonomics; lightweight model/store frontend aligned to JSON:API; forum-native mental model.
- **Weaknesses**: opinionated linear discussion+post model (limits Reddit-trees / Discord realtime); Mithril is niche (irrelevant — chatom is Vue); many advanced capabilities are extension-composition rather than generalized core primitives.
- Sources: docs.flarum.org/extend/models/, docs.flarum.org/extend/start/, api.docs.flarum.org/php/v1.1.0/flarum/extend, flarum.org/extension/fof/best-answer.

### Discourse
- **categories + topics + posts** (categories are first-class objects, heavier than tags). Default presentation = flat chronological post stream; "reply-to" is contextual linkage, not a primary tree. **Nested replies are a newer optional mode** that creates a `nested_topic` record and computes reply counts down ancestry; disabling removes it → even Discourse treats flat as the core truth and nesting as an add-on.
- **Trust levels TL0–TL4** (New/Basic/Member/Regular/Leader; TL4 = manual staff grant). It's a reputation-governance layer, not just permissions: posting, edit windows, PMs, flags, tagging all vary by TL/group. *Powerful but a product philosophy, not a generic requirement.* Borrow staged capability unlocks; don't make engagement-derived trust the architecture center — use explicit RBAC groups first.
- **"Top" period score** (documented, defaults): `log(max(views,1))·2 + first_post_likes·0.5 + min(total_likes/posts, 3) + post_count_bonus + log(max(posts,1))`, ties broken by bumped_at; penalty for <10 posts.
- Tags + tag groups + parent-child tag groups + per-category tag restrictions + required tag groups + synonyms + watched-word auto-tagging.
- Ember plugin surface (large, framework-coupled) — costlier to reason about than Flarum.
- Sources: meta.discourse.org/t/trust-level-permissions-reference/224824, blog.discourse.org/2018/06/understanding-discourse-trust-levels, meta.discourse.org (top-score, structured tagging 48260, spam 264020).

### Others (lessons only)
- **NodeBB** (Redis/Mongo): KV/document modeling for high write throughput + flexible plugin data. Lesson: for chatom keep relational backbone + selective JSON fields; don't adopt a Redis/Mongo worldview.
- **Lemmy** (Rust, ActivityPub): lesson = if federation might *ever* matter, design stable object IDs, actor/object boundaries, moderation/event semantics now (touches IDs, visibility, lifecycle from day one). Don't bolt federation on later. chatom's Outbox + webhooks + stable IDs are a head start.
- **XenForo/phpBB** (PHP lineage): boring relational schemas + explicit admin controls survive decades, but old template/plugin systems accrete complexity — avoid.
- **Reddit**: ranking + nested comments + subreddit semantics dominate architecture. Only adopt deep trees if branching ranking is your *primary* UX.
- **Discord Forum channels**: forum-shaped containers inside a chat-native system; discovery/moderation/permanence weaker than forum-first products. (chatom is the inverse case — a chat core *growing* a first-class forum, so invest in real thread metadata.)

---

## Recommended design FOR chatom (reusing its primitives)

### Channel = topic/discussion
The forum uses chatom's existing `channels` table (panel discriminator + ChannelType). A new ChannelType `forum_topic` (registered in the config registry) carries the typed MemberRole×ChannelAction grants. Forum-specific topic metadata goes in a **forum package table `forum_topics(channel_id PK, ...)`** (1:1 with channel), NOT new columns on the hot channels table — except the few generic ones (see boundary section).

### Message = post
Reuse `messages`: OP = the message with sequence_no/post_number = 1, pointed to by `forum_topics.first_message_id` (mirrors Flarum first_post_id). Replies = later messages in the same channel. Body stays the ProseMirror JSON document + PlainTextRenderer plaintext (already projected — good, Flarum-style). The existing threads columns (parent_id, thread_root_id, reply_count) already support flat-with-reply-refs and optional nesting.

### Rendering modes (one data shape, three views)
`forum_topics.forum_mode ∈ {flat, flat_with_reply_refs, nested}`:
- flat: order by sequence_no, ignore parent_id.
- flat_with_reply_refs: order by sequence_no, show "reply to X" using parent_id.
- nested: render tree via parent_id + thread_root_id + **depth** (add a cached depth column on messages ONLY if nesting ships — see open Q).

### Q&A / accepted answer
`forum_topics.accepted_message_id` (+ accepted_at, accepted_by_member_id). One pointer; no answer table unless multiple/historized answers are needed.

### Taxonomy
Categories AND tags, separate jobs (see Q5 design below). Categories = security/moderation/IA boundary; tags = cross-cutting facets/workflow.

### Ranking
Stored score columns on `forum_topics` (feed/top) and a `forum_message_vote_stats` side table (comment best). Dirty-flag + queued recompute + time-bucketed sweep. Formulas in Q4 section.

### Moderation
3 layers (Q6). Reuse the message pipeline as the publish gate; reuse RBAC registry; add a member risk-state/trust band.

### Notifications / read-tracking / search / SEO
Reuse Mention table (mention producer), Outbox + webhooks (durable fanout + integrations), BroadcastDriver (realtime), SearchDriver (Postgres FTS driver first), cursor pagination. Forum needs its own read-tracking (high-watermark + new-since), distinct from chat's last_read pointer. (Q7.)

---

## CORE TABLE ENHANCEMENTS vs FORUM-PACKAGE-ONLY (the boundary)

**Boundary test (all four must hold for a field to be CORE):** (1) needed to deliver/authorize/order/hide a message in *every* product mode (chat, support inbox, feed, forum); (2) >80% of channels/messages actually use it; (3) on the primary chat/inbox render query path; (4) omitting it would force awkward joins on nearly every request.

### CORE (genuinely generic — safe to add to chatom)
| Field / change | Table | Rationale |
|---|---|---|
| `title` (nullable) | channels | Universal: chat group names, support subjects, forum titles. Already title-ish for groups. |
| `locked_at` / `locked` (coarse write-state) | channels | Generic: any channel can be locked. Timestamp > boolean (keeps event time). |
| coarse message visibility status enum (visible/hidden/deleted/pending) | messages (already has status + soft-deletes) | Reusable enforcement hook for abuse/compliance — chatom already has `status`; ensure it includes a `pending`/`hidden` value usable as the pipeline's moderation gate. |
| emoji reactions | reactions (exists) | Keep emoji-only in core. |
| `depth` (cached) | messages | ONLY if nested forum mode ships AND core wants generic sub-conversation rendering. Otherwise package-only. (Open Q.) |

### FORUM-PACKAGE-ONLY (do NOT add to core)
| Concern | Where | Rationale |
|---|---|---|
| slug, view_count, pinned_at, closed_at, answer/accepted_message_id, forum_mode, seo_meta, sort_mode | `forum_topics(channel_id PK,...)` | Forum semantics; view_count is a hot mutable counter → never on channels. |
| category, tags membership | `forum_categories`, `forum_tags`, `forum_topic_tags`, `forum_tag_groups`, `forum_category_tag_rules` | Taxonomy is forum-domain; relational not JSON. |
| up/down votes (rows) | `forum_message_votes(message_id,member_id,vote)` | Votes = constrained decision data (one-per-user, audit, ordering) — NOT reactions-with-2-emojis. |
| vote aggregates + ranks | `forum_message_vote_stats(message_id PK, up,down,score,wilson,controversy,updated_at)` | Mutable aggregates off the hot table. |
| topic feed/top scores | `forum_topics.hot_score,best_score,top_score_*` + `forum_topic_daily_stats` | Stored ranks + daily rollups for period top. |
| edit history | `forum_message_revisions(id,message_id,editor_id,before,after,created_at)` append-only | Never inline JSON on messages. |
| moderation workflow | `forum_moderation(id,message_id,status,reason,actor,approved_at,hidden_at)` + `forum_flags` queue | Workflow ≠ coarse visibility. |
| nested-tree fast reads | optional `forum_message_paths` (closure/ltree) | Add only if deep nesting at scale. |
| member trust/risk band | `forum_member_trust(member_id, level, counters, updated_at)` | Discourse-style staged capabilities, package concern. |
| forum read-tracking | `forum_topic_user_state(member_id, channel_id, last_seen_post_number, last_read_at, notification_level)` + per category/tag new_since | Distinct from chat last_read pointer. |
| subscriptions/watch | `forum_subscriptions(member_id, target_type, target_id, level)` | muted/normal/tracking/watching. |

**PG hot-table rules:** keep messages append-heavy & narrow; no often-changing counters on it; index dominant paths only `(channel_id, sequence_no)` / `(channel_id, created_at DESC, id DESC)`, partial index `WHERE status='visible'`; feature indexes live on package tables; partition messages only at very high volume (time-based, or hash by channel_id) — partitioning fixes scale, not schema bloat (PG docs).

---

## Concrete data-model / API / algorithm proposals

### Forum tables (package)
```
forum_topics(channel_id PK→channels, slug UNIQUE, first_message_id, accepted_message_id NULL,
             accepted_at NULL, accepted_by_member_id NULL, forum_mode ENUM, sort_mode ENUM,
             view_count INT DEFAULT 0, pinned_at NULL, closed_at NULL, locked_reason NULL,
             category_id→forum_categories NULL, hot_score DOUBLE, best_score DOUBLE,
             needs_rerank BOOL, score_updated_at, seo_meta JSONB, timestamps)
forum_categories(id, parent_id NULL, slug, title, position, default_channel_type, config JSONB, acl ...)
forum_tags(id, parent_id NULL, slug, title, type ENUM[facet|topic_type|pseudo_category|workflow|audience],
           is_restricted BOOL)
forum_tag_groups(id, name, parent_tag_id NULL)            forum_tag_group_members(tag_group_id, tag_id)
forum_topic_tags(channel_id, tag_id)                      PK(channel_id, tag_id)
forum_category_tag_rules(category_id, tag_group_id, required BOOL, min_count, max_count, exclusive BOOL, display_order)
forum_message_votes(message_id, member_id, vote SMALLINT)  PK(message_id, member_id)
forum_message_vote_stats(message_id PK, up_count, down_count, score, wilson, controversy, last_vote_at, needs_rerank)
forum_message_revisions(id, message_id, editor_id, body_before JSONB, body_after JSONB, created_at)
forum_moderation(id, message_id, status, reason_code, note, actor_id, prev_state, new_state, rule_fired, created_at)
forum_flags(id, message_id, flagger_member_id, reason, created_at, resolved_at)
forum_member_trust(member_id PK, level SMALLINT, topics_entered, posts_read, read_minutes, likes_given,
                   likes_received, replies, last_recalc_at)
forum_topic_user_state(member_id, channel_id, last_seen_post_number, last_read_at, notification_level)  PK(member_id,channel_id)
forum_subscriptions(id, member_id, target_type ENUM[topic|category|tag], target_id, level ENUM)
forum_topic_daily_stats(channel_id, day, views, posts, likes, op_likes)  PK(channel_id, day)
```

### API (REST, cursor pagination, Resource projections)
- `GET /forum/topics?category=&tag=&sort=hot|top|latest|new&cursor=` → topic list (uses forum_topics ranks).
- `POST /forum/topics` → creates channel (type forum_topic) + forum_topics row + first message (one tx, Outbox event).
- `GET /forum/topics/{slug}?mode=&cursor=` → topic + posts (flat/nested per forum_mode); per-viewer projection merges viewer vote/read-state (see projection dossier OQ#4).
- `POST /forum/messages/{id}/vote {value:+1|-1}` → forum_message_votes upsert, sync counter bump, mark needs_rerank, return per-viewer projection.
- `POST /forum/topics/{slug}/accept {message_id}` → set accepted_message_id (RBAC gated).
- `POST /forum/messages/{id}/flag`, moderation queue endpoints.
- Read-tracking: `POST /forum/topics/{slug}/read {post_number}`.

### Ranking formulas (computed in SQL/app, stored)
- **Default feed (Reddit-hot variant):** quality = `(up−down) + 0.6·emoji_weight_sum + 1.2·ln(1+reply_count) + (accepted?2:0)`; `hot = sign(quality)·log10(max(|quality|,1)) + (epoch(created_at)−1134028003)/45000`. (Reddit epoch 1134028003, decay 45000.)
- **Comment best (Wilson 80%, z=1.281551565545):** `(p + z²/2n − z·√(p(1−p)/n + z²/4n²)) / (1 + z²/n)`, p=up/n, n=up+down; + modest accepted_answer_bonus 0.05–0.15.
- **HN gravity alt:** `(P−1)/(T_hours+2)^1.8`.
- **Discourse "top" period:** `log(max(views,1))·2 + first_post_likes·0.5 + min(total_likes/posts,3) + post_count_bonus + log(max(posts,1))`, computed over `forum_topic_daily_stats` rollups (7/30/365-day), tie-break bumped_at.
- **Emoji→vote weighting:** map emojis to semantic weights (positive +1, strong +1.5, social 0, negative −1) so reactions don't overpower explicit votes.
- **Recompute strategy:** on vote → bump raw counter sync + set needs_rerank; worker recomputes dirty rows every few seconds (FOR UPDATE SKIP LOCKED); time-decay sweep by bucket (last 24h every few min, 1–7d hourly, older only on activity). Indexes: `(hot_score DESC) WHERE deleted_at IS NULL`, `(category_id, hot_score DESC)`, `(bumped_at DESC)`, comments `(parent_post_id, best_score DESC)`.

### Taxonomy permission model (category-first)
- Category ACL is the security boundary (view/create/reply/edit_own/moderate/manage_tags). Tag ACL is write/moderation-time (use/apply/remove/create). **Tags must NOT change visibility** (avoids a second leaky security system); a rare `is_private` tag must compile to an explicit ACL scope record, not be interpreted ad hoc. Maps onto chatom's MemberRole×ChannelAction: category baseline → tag constraints → trust-state restrictions, evaluated before message accept.
- SEO: index `/c/{category-slug}` + curated high-value `/t/{tag-slug}`; noindex/canonicalize tag-intersections & faceted permutations (Google faceted-nav crawl-budget warning, Dec 2024).

### Moderation pipeline (reuse chatom pipes)
Ordered pipes, each returns `ACCEPT | REJECT | QUEUE_FOR_APPROVAL | PUBLISH_SHADOW | SOFT_DELETE | REQUIRE_EDIT` + machine reason:
`AuthPipe → AccountStatePipe → ChannelPermissionPipe(RBAC) → RateLimitPipe → ContentLimitsPipe(links/images/mentions caps for new users) → LinkAndMediaPolicyPipe → SpamClassifierPipe(Akismet/heuristic) → ApprovalPolicyPipe(first N posts) → PersistencePipe → ModerationEventPipe(audit)`.
Trust defaults (from Discourse): new users first-day throttle (~10 replies/3 topics/day), TL0 caps (5 links/5 images/2 mentions, 30s between posts), edit windows 24h low-trust / 30d trusted, auto-hide a topic after flags from ~5 unique users, auto-silence new user after ~3 unique flaggers, first 1–3 posts require approval. Soft-delete = default moderator action (preserves audit/appeal). Shadow-ban = specialized, not routine. Audit row: actor/target/channel/action/prev/new/rule/reason/note/ts.

### Notifications / read-tracking / search / SEO (reuse contracts)
- **Subscriptions** with explicit levels (muted/normal/tracking/watch_first_post/watching) for topic/category/tag; `NotificationPreference` for channel+frequency; immutable `Notification` rows with dedupe key (`reason:member:post`).
- **Mention table** = one event producer (create at cook-time, unique (message_id, mentioned_member_id, type)), fanned out via pipeline — not the universal notification source.
- **Delivery**: write domain rows + Outbox in one tx; worker (FOR UPDATE SKIP LOCKED) dispatches BroadcastDriver (realtime), email (digest vs immediate; Discourse mailing-list = 1 email/post overriding digest), PushDriver, webhooks (downstream integration, not internal fanout). Cursor pagination for notification/feed/topic streams.
- **Read-tracking** (forum-specific, NOT chat's last_read pointer): high-watermark `last_seen_post_number` + new-since timestamps per category/tag. "new" = created after member.new_since; "unread" = posts after last_seen in tracked/watched topics.
- **Search**: PostgreSQL FTS (tsvector, weighted fields) as default SearchDriver impl + pg_trgm for typo/autocomplete/title/tag/username; SQL faceting (category/tag/author/solved/date). Materialized `search_document` table fed async from Outbox. Add Meilisearch (low-ops fuzzy+facets) or Manticore (search-as-first-class subsystem) only behind SearchDriver when PG FTS becomes painful (millions of posts, heavy typo search, complex facet counts under concurrency). Avoid cursor pagination for relevance-sorted search unless sort key is deterministic.
- **SEO**: canonical ID-based slug-tolerant URLs `/t/{topic-id}-{slug}` with 301 to current slug; crawlable HTML-first topic pages, JS as progressive enhancement (composer/reactions/live); include OP on later paginated pages; `DiscussionForumPosting` on discussions, `QAPage` ONLY on true single-question pages, comments as `Comment` not `Answer` unless real answers; sitemaps. (Google forum structured-data + Dec-2024 faceted-nav guidance.)

---

## Phased vertical slices (tracer bullets, dependency order — each shippable & reviewable)

1. **forum-topic channel type + forum_topics 1:1 table.** Register ChannelType `forum_topic`; create topic = channel + forum_topics + first message in one tx + Outbox; title/slug; GET topic (flat) + post list (cursor). End-to-end thinnest path. (Depends on: nothing new in core except generic `title`/`locked_at` if not present.)
2. **Taxonomy: categories + tags + topic_tags + category_tag_rules** + category-first ACL + filtered topic list. (Depends on 1.)
3. **Votes: forum_message_votes + vote_stats + sync counters + per-viewer "myVote" projection** (reuse projection hook from projection dossier). Wilson best-sort for comments. (Depends on 1; pairs with projection OQ#4.)
4. **Ranking: hot_score/top + daily_stats rollup + dirty-flag queued recompute job + time-bucket sweep.** Feed sorts hot/top/latest/new. (Depends on 3.)
5. **Accepted answer + Q&A view** (accepted_message_id, RBAC-gated accept, answer-first ordering). (Depends on 1,3.)
6. **Read-tracking + subscriptions + notifications via Outbox/BroadcastDriver/Mention** (watch levels, unread/new-since, digest job). (Depends on 1; reuses core Outbox.)
7. **Moderation: pipeline pipes (rate/content limits, approval, spam) + flags queue + forum_moderation audit + member trust bands.** (Depends on 1; reuses core message pipeline + RBAC.)
8. **Search: PG-FTS SearchDriver impl + search_document projection fed from Outbox + faceting.** (Depends on 1,2.)
9. **SEO: SSR/crawlable topic pages + canonical URLs + JSON-LD + sitemaps.** (Depends on 1,2; frontend-heavy.)
10. **(Optional) nested mode**: depth column + closure/ltree path table + tree render. (Depends on 1; gated by open Q.)

---

## Open questions for the owner (genuine forks only)

1. **Forum threading default: flat-first vs nested-first?** Recommendation = flat-first with optional per-topic nested mode (Flarum/Discourse-classic). Going nested-first (Reddit/HN) changes the data model (mandatory depth/path on the hot path) and the whole UX. Pick before slice 1 since it sets the messages-table contract.
2. **Does `depth` (and nested rendering) belong in CORE or forum-package?** If chatom core wants generic sub-conversation trees (threads-v2) reusable beyond forum, put `depth` + tree reads in core; if nesting is forum-only, keep it package-only. This is the one CORE column genuinely on the fence.
3. **Trust/reputation model: explicit RBAC-only, or Discourse-style auto-promotion?** Recommendation = explicit RBAC groups + a thin trust band first; full engagement-derived auto-promotion (TL2/TL3 thresholds) is a product philosophy — opt-in, later. Confirm appetite.
4. **Federation (ActivityPub) on the roadmap at all?** If "maybe ever," we should lock stable public object IDs + actor/object boundaries + moderation/event semantics now (cheap now, expensive retrofit — Lemmy's lesson). If "never," skip.
5. **Search engine target:** ship PG-FTS only, or design the SearchDriver Meili/Manticore impl in parallel? (Affects how much we invest in the driver abstraction up front.)

## Risks
- Bloating the hot `messages` table with forum counters/columns → heap/index bloat at scale. Mitigation: the boundary table above; resist "just one column."
- Treating votes as 2 reserved emoji reactions → can't do one-vote-per-user/ranking/audit cleanly. Mitigation: dedicated vote table.
- Recomputing ranks on every vote → O(N) re-sort storms. Mitigation: dirty-flag + queued partial recompute + time-bucket sweep.
- Tags acting as a second (leaky) ACL system. Mitigation: category-first security; tags never change visibility.
- JS-only rendered topic pages → SEO loss. Mitigation: HTML-first SSR for topic/category pages.
- Coupling forum semantics into core ChannelType behavior → core bloat. Mitigation: forum is a package; core only gains the generic ChannelType `forum_topic` registration hook + 1–2 generic columns.

## Citations (deduped)
- Flarum: docs.flarum.org/extend/models/ ; docs.flarum.org/extend/start/ ; api.docs.flarum.org/php/v1.1.0/flarum/extend ; docs.flarum.org/extend/permissions/ ; flarum.org/extension/fof/best-answer ; discuss.flarum.org/d/23428 ; github.com/clarkwinkelmann/flarum-ext-first-post-approval
- Discourse: meta.discourse.org/t/trust-level-permissions-reference/224824 ; blog.discourse.org/2018/06/understanding-discourse-trust-levels ; meta.discourse.org/t/understanding-discourse-trust-levels/90752 ; meta.discourse.org/t/set-up-structured-tagging.../48260 ; meta.discourse.org/t/tips-for-preventing-spam/264020 ; meta.discourse.org/t/what-is-mailing-list-mode/46008 ; community.lsst.org/t/understanding-...-flat-threading/150
- Ranking: elyseum.net/insights/reddit/algorithm ; medium.com/hacking-and-gonzo/how-hacker-news-ranking-algorithm-works-1d9b0cf2c08d ; github.com/streamich/content-ranking
- SEO/search: developers.google.com/search/blog/2024/12/crawling-december-faceted-nav ; developers.google.com/search/docs/appearance/structured-data/discussion-forum ; postgresql.org/docs/current/ddl-partitioning.html ; postgresql pg_trgm docs
