---
title: Forum (Q&A)
description: The axiomasoft/chatom-forum package — a Q&A surface built on the core channel-type framework, on its own space, with topics, voting, accepted answers, moderation, read tracking, subscriptions, ranking, taxonomy and search.
outline: [2, 3]
---
<!-- Generated from packages/forum/docs/index.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Forum (Q&A)

`axiomasoft/chatom-forum` turns the chat domain into a **Q&A forum** — topics, threaded answers, up/down votes, an accepted answer, moderation, read tracking, watch subscriptions, a Reddit-style hot feed and full-text search. It adds **no new engine**: a forum topic *is* a channel of a new `forum_topic` [channel type](/concepts/channels-and-messages), a post *is* a message, and every gate is a [grant](/concepts/members-and-grants) on that type. The forum is the second worked dogfood of the channel-type framework (the first being the default messenger).

It runs on its **own [space](/concepts/spaces)**, so its channels, messages and members live in isolated `forum_*` tables, separate from the default chat messenger.

[[toc]]

## Installing the package

Install `axiomasoft/chatom-forum`; it registers with the engine. To switch it off, list `chatom.forum` in `chatom.plugins.disabled`:

```sh
composer require axiomasoft/chatom-forum
npm install @axiomasoft/chatom @axiomasoft/chatom-forum
```

The npm package supplies the headless client and Vue UI; it has no React adapter. Then provision the server schema:

```sh
php artisan chatom:schema:sync
php artisan migrate
```

The `Chatom\Forum\ForumServiceProvider` is auto-discovered and registers one plugin, `Chatom\Forum\ForumPlugin` (`chatom.forum`, see [Plugins](/advanced/plugins)). Forum depends on core and uses its file SPI; it has no required attachments-package dependency. For the supplied upload implementation, install `axiomasoft/chatom-attachments`; the forum space keeps files off until the host binds a file model ([Files in the forum space](#files-in-the-forum-space)). Its declarations are compiled once into the plugin graph — config-cache safe — and:

1. **Declare the `forum_topic` channel type** as a readonly `ChannelTypeDefinition` (`ForumPlugin::channelType()`). A host app that pre-declares `forum_topic` under its own `chatom.channel_types` **wins** (an explicit override is never clobbered).
2. **Declare the forum space provider** (`Chatom\Forum\ForumSpaceProvider`) and the forum schema, config sections and projection rebuilders.
3. **Mount the REST routes** under the same prefix + middleware as core, and register the `chatom:forum:rerank` command.
4. **Contribute the content-limit, rerank and search-projection stages** to core's message lifecycle, and **declare the ten `forum.*` operations** that every write endpoint runs through ([Operations](#operations)).

The provider itself only merges the `chatom-forum` config, loads the migrations and offers the config for publishing.

A second space that claims the forum topic table on the forum's connection is refused when definitions compile (`FORUM_MULTIPLE_CONTEXTS`); `php artisan chatom:doctor` reports the same condition in its `forum.context` slice.

### The forum space

Publish the forum configuration with `php artisan vendor:publish --tag=chatom-forum-config`.

```php
// config/chatom-forum.php
'space' => 'forum',
```

`config('chatom-forum.space')` is the **single** source for the space name — the space provider, the per-space models and every side-table migration read it. A host app may rename it before the registry builds.

::: warning It must not be `default`
The forum requires its own space. Sharing the default messenger space is unsupported — the provider throws `ForumSpaceMisconfiguredException` (fail-fast) rather than silently clobbering the default space.
:::

### Files in the forum space

The forum space declares the core and forum entities only (`channel`, `member`, `message`, `reaction`, `mention`) and has `reactions` and `threads` on, `pins` and `attachments` off. It ships no file model. To keep files on forum posts, scaffold the missing per-space model, bind it and switch the feature on:

```sh
php artisan chatom:make-space forum --entities-only
```

```php
// config/chatom-forum.php
'models' => ['attachment' => \App\Chatom\Models\ForumAttachment::class],
'features' => ['attachments' => true],
```

`--entities-only` writes into `app/Chatom/Models` the per-space models the registered forum space does not bind yet and leaves a file that already exists untouched; it writes no provider and creates no table. `chatom-forum.models` (entity → model class) and `chatom-forum.features` (feature → bool) are laid over the forum defaults. A model must use `HasChatomSpace` (a global model would write to the default space's tables), and switching `attachments` (or `pins`) on without its model fails when the definitions compile (`CAP-ATT-001` for files). Rows already in `chatom_forum_attachments` are not touched; until the host binds a model, deleting a forum post that still has such rows is refused (`attachment_purge_blocked`) and `chatom:attachments:sweep` skips the forum space.

## The `forum_topic` channel type

The type is declared entirely in `ForumPlugin::channelType()` — one readonly `ChannelTypeDefinition`:

| Flag | Value | Meaning |
| --- | --- | --- |
| `typing_events` | `true` | typing indicators on |
| `read_events` | `true` | read receipts fan out |
| `reactions` | `true` | emoji reactions on |
| `threads` | `true` | threaded replies |
| `slow_mode_seconds` | `5` | a floor to curb flood posting |

### The grant matrix

Every forum capability is a `ChannelAction` grant on the `forum_topic` type, derived from the `ChannelAction` / `MemberRole` enums (no magic strings). The matrix from `ForumPlugin::channelType()`:

| `MemberRole` | Granted `ChannelAction`s |
| --- | --- |
| `Owner` | **all** actions (every `ChannelAction` case) |
| `Moderator` | `SendMessage`, `EditOwnMessage`, `DeleteOwnMessage`, `DeleteAnyMessage`, `UpdateChannel`, `RemoveMembers`, `PinMessage`, `MuteMembers`, `AddReaction`, `InteractWithExtension`, `CreateTopic`, `AcceptAnswer`, `ManageTags` |
| `Member` | `SendMessage`, `EditOwnMessage`, `DeleteOwnMessage`, `AddReaction`, `InteractWithExtension`, `CreateTopic`, `AcceptAnswer` |
| `Guest` | `AddReaction` |

The forum leans on a handful of these actions for its own semantics:

- **`CreateTopic`** — open a topic. Evaluated against the seat role a new author is given (`config('chatom-forum.creator_role')`, default `member`), so the create gate is pure grant logic — an author whose role lacks `CreateTopic` gets `403`, no ad-hoc role check.
- **`AcceptAnswer`** — mark a post as the topic's answer.
- **`ManageTags`** — apply a restricted tag.
- **`DeleteAnyMessage`** — the moderator gate: hide/restore a post, view and resolve the flag queue, and see hidden posts in a topic.
- **`InteractWithExtension`** — the gate a vote is checked against.

## Topics

### Open a topic

```
POST {prefix}/forum/topics          → chatom.forum.topics.store
```

Authorized by the `forum_topic` **`CreateTopic`** grant for the configured creator role — a denied actor gets `403 action_not_allowed`, no role check in the controller.

**Body** (`CreateTopicRequest`):

| Field | Rules | Notes |
| --- | --- | --- |
| `title` | `required, string, max:255` | The slug is **derived** from the title server-side, never accepted from the client. |
| `content` | `required_without:body, nullable, array` | The structured first-post document… |
| `body` | `required_without:content, nullable, string` | …or a plain body. At least one is required, so a topic is never opened empty. |
| `forum_mode` | `sometimes, nullable, string` | One of `config('chatom-forum.forum_modes')`. Defaults to `config('chatom-forum.forum_mode')` (`flat`). |
| `category` | `sometimes, nullable, string` | Placement category **slug** (the visibility boundary). |
| `tags` | `sometimes, array` of `string` | Facet tag slugs. |

The `forum.create-topic` operation opens the topic in **one space transaction**:

1. Create a `forum_topic` channel (the title travels on the create — no follow-up update).
2. Insert the `chatom_forum_topics` sidecar row with the derived slug, the `forum_mode` and the resolved category.
3. Sync the validated tag set.
4. Send the **first post through `MessageService::send`** — so it traverses the full send pipeline and writes the [outbox](/packages/webhooks/outbox-and-relay), never a raw `Message::create`.
5. Stamp `first_message_id`.

A failure at any step rolls the channel *and* the topic back whole — no orphans.

::: tip Taxonomy is validated before the transaction opens
Category existence, tag existence, the restricted-tag grant and the category↔tag-group rules are all enforced in the operation's Authorize and Validate stages, **before** the transaction opens, so a taxonomy violation never leaves a half-open topic. An unknown category or tag slug is `422`; applying a restricted tag without the `ManageTags` grant is `403`.
:::

::: tip Slug uniqueness is race-safe
The slug unique index is the source of truth. An optimistic probe picks `base`, `base-2`, `base-3`, … for the common sequential-duplicate case; a rare concurrent collision throws `UniqueConstraintViolationException`, that attempt's savepoint rolls back, and the operation re-derives against the now-committed competitor and retries (bounded at 5 attempts).
:::

An optional **`X-Idempotency-Key`** header makes the call safe to retry: the same key and the same body replays the topic the first call opened (`201`, same resource, no second topic, post or event); the same key with a different body is a conflict.

**Response** `201` — a [topic resource](#the-topic-resource).

### List topics

```
GET {prefix}/forum/topics           → chatom.forum.topics.index
```

A filtered, sorted, cursor-paginated topic list.

| Query param | Notes |
| --- | --- |
| `sort` | `hot` \| `top` \| `latest` \| `new`. Absent/unknown keeps the default order (`created_at DESC`). See [Ranking](#ranking--the-feed). |
| `category` | Category **slug**. An unknown slug narrows to an empty page (a no-match sentinel), never a `404` — an unknown filter must not silently widen the result. |
| `tag` | Tag **slug**, same unknown-slug behaviour. A tag never gates *visibility* — only which topics appear. |
| `cursor`, `limit` | Same cursor shape as [core lists](/reference/rest-api#cursor-pagination). An omitted `limit` is 20, then capped at `max_limit`. |

Each topic in the page carries a **batched, per-viewer unread indicator** under `viewer_state` (see [Read tracking](#read-tracking)). The batch is page-size-independent: one query for the viewer's watermarks, one for each topic's latest post ordinal, one for the viewer's muted topics — no per-topic N+1.

### Show a topic

```
GET {prefix}/forum/topics/{slug}    → chatom.forum.topics.show
```

The topic plus its **flat post list**. Resolving an unknown slug is `404 channel_not_found`; visibility is enforced through the space channel policy (`view`) on the topic's channel.

The post list reuses core's **cursor-paginated channel history** (cursor key `created_at + id`), nested under `posts` with its full envelope preserved (`posts.meta.next_cursor` present so the client can page):

```json
{
  "data": { "channel_id": "01J...", "slug": "how-to-...", "accepted_message_id": "01J...", "...": "..." },
  "posts": {
    "data": [ { "id": "01J...", "body": "...", "viewer_state": { }, "extra": { } } ],
    "meta": { "next_cursor": "eyJ..." }
  }
}
```

Each post carries:

- **Shared, cacheable facts** under the post's space-extras `extra` block (`post.extra.vote.{score,up_count,down_count}`, `post.extra.is_accepted`) — the vote aggregate and an `is_accepted` flag against the topic's single accepted-answer pointer, merged via `withSpaceExtras` (`ForumPostVote::extra` / `ForumPostAccepted::extra`).
- **A per-viewer `viewer_state`** — `own_reactions`, `capabilities` (`can_edit`, `can_delete`, plus the forum's `can_accept`), any extension projection (a [poll](/concepts/per-viewer-projection#per-extension-state)'s `voted`/`option_ids`), and the viewer's own `vote` (`{ myVote }`). See [Per-viewer projection](/concepts/per-viewer-projection).

::: tip Moderators see hidden posts
A moderator (the `DeleteAnyMessage` grant on the topic channel) sees hidden posts inline; a non-moderator's page excludes them. This is a **row filter over the same cursor key** core uses, so paging stays stable per viewer — a hidden post simply drops out, the cursor never shifts.
:::

`can_accept` is a forum concern (core's projection knows nothing about `AcceptAnswer`), computed **once per request** through the same evaluator the accept endpoint enforces (`ForumTopicAuthorization::canAcceptAnswer`) — never reimplemented inline, never per-post.

### The topic resource

`ForumTopicResource` is a read-only transformation of an already-loaded `ForumTopic`:

```json
{
  "channel_id": "01J...",
  "slug": "how-to-cursor-paginate",
  "first_message_id": "01J...",
  "accepted_message_id": null,
  "accepted_at": null,
  "accepted_by_member_id": null,
  "forum_mode": "flat",
  "sort_mode": "latest",
  "view_count": 0,
  "pinned_at": null,
  "closed_at": null,
  "category_id": null,
  "hot_score": 0,
  "top_score": 0,
  "needs_rerank": false,
  "score_updated_at": null,
  "seo_meta": null,
  "tags": [ ],
  "created_at": "2026-06-30T10:00:00+00:00",
  "updated_at": "2026-06-30T10:00:00+00:00",
  "viewer_state": null
}
```

`closed_at` is reserved topic metadata; this release provides no forum close/reopen operation or reply restriction based on that field. Channel archiving uses the core channel lifecycle.

`tags` is present only when the relation was eager-loaded (the list does). `viewer_state` is **sparse** — `null` unless there is something unread — so a cached shared resource never carries one viewer's read state.

## The accepted answer

```
POST {prefix}/forum/topics/{slug}/accept   → chatom.forum.topics.accept
```

Marks a single post as the topic's answer. Authorized by the member+grant path (`ForumTopicAuthorization::canAcceptAnswer`): the actor must be a member of the topic channel **with the `AcceptAnswer` grant** — a non-member or a member lacking it gets `403`.

**Body**: `message_id` — the post to accept.

The `forum.accept-answer` operation runs a **belonging guard + pointer stamp + rerank flag** in one space transaction:

- **Belonging guard** — the post must belong to the topic's own channel (the topic and channel share a key). A message of another topic answers `404 message_not_found`, exactly like an unknown id — you cannot stamp an unrelated message as this topic's answer, nor probe posts of topics you cannot see.
- **Single pointer** — a topic has at most one accepted answer, stamped with `accepted_at` / `accepted_by_member_id`, and `needs_rerank` is flipped.

::: tip Idempotent by construction
Re-accepting the already-accepted post is a no-op re-stamp; accepting a different post switches the single pointer. There is no multi-accept and no history in this slice.
:::

## Votes

```
POST {prefix}/forum/messages/{id}/vote   → chatom.forum.messages.vote
```

Up/down voting on a post, stored in a **dedicated `forum_message_votes` table** (votes are *not* a core extension, so they never flow through the core viewer projection). Authorized by `ForumVoteAuthorization::canVote` — channel membership **plus the `InteractWithExtension` grant** — a non-member gets `403`.

**Body**: `value` — `required, integer, in:-1,0,1` (`+1` up, `-1` down, `0` clear).

The `forum.cast-vote` operation runs the ballot write + tally recompute + stats upsert in one space transaction:

- **`value = +1`/`-1`** sets or switches the voter's ballot.
- **`value = 0`**, *or re-sending the value the voter already holds*, clears it — so the vote button is a pure toggle (tap up twice to undo).
- The ballot is written via `updateOrCreate` keyed on the unique `(message_id, member_id)` pair (never a read-then-write that could double-count).
- The aggregate is **recomputed from the vote rows** in the same transaction (never incremented), so counters cannot drift, and the topic is dirty-flagged for the reranker.

**Response** — the voter's per-viewer projection:

```json
{ "vote": { "myVote": 1, "score": 12, "up_count": 14, "down_count": 2 } }
```

### Wilson score

The forum's `WilsonScore` service computes the **Wilson 80% lower confidence bound** (z = `1.281551565545`) as the comment-best ranking key — persisted onto `forum_message_vote_stats.wilson`:

```
n = up + down,  p = up / n
wilson = (p + z²/2n − z·√(p(1−p)/n + z²/4n²)) / (1 + z²/n)
```

With `n = 0` there is no evidence, so `wilson = 0`. This makes a `9/1` post outrank a `90/40` one only when the evidence supports it, and keeps a lone up-vote from beating `50/3`.

## Moderation

Post-hoc moderation — community flags, moderator hide/restore, and the flag queue. Every write goes through a forum operation (the only transactional boundary); moderator actions are grant-gated on **`DeleteAnyMessage`**.

| Endpoint | Route name | Who | Effect |
| --- | --- | --- | --- |
| `POST forum/messages/{id}/flag` | `messages.flag` | any topic member (once) | Report a post. Idempotent refresh on repeat. Verifies the post belongs to a forum topic (else `422`). `201` flag resource. |
| `POST forum/messages/{id}/hide` | `messages.hide` | `DeleteAnyMessage` | Set status `Hidden`, record an audit row (prev→new), resolve any open flags on the post. |
| `POST forum/messages/{id}/restore` | `messages.restore` | `DeleteAnyMessage` | Revert to the pre-hide status, record an audit row. |
| `GET forum/topics/{slug}/flags` | `topics.flags` | `DeleteAnyMessage` | The open-flag queue for a topic, cursor-paginated. |
| `POST forum/flags/{id}/resolve` | `flags.resolve` | `DeleteAnyMessage` | Stamp the flag resolved + audit row. An already-resolved flag is `422`. `204`. |

Hide and restore require a JSON `revision` field containing the revision the moderator read. A competing edit or moderation action makes that revision stale, so the post and its audit trail stay unchanged.

::: warning Pre-publish gating is default-off; approval-hold is deferred
The `forum_topic` type appends one pre-publish pipe, `ContentLimitsPipe`, gated on a stored trust band (`chatom_forum_member_trust`). Both are **default-off / permissive** — with the shipped defaults a forum post behaves exactly like a message. A gate only activates when a host raises a threshold in `config('chatom-forum.moderation.*')`.

:::

### Moderation configuration

```php
// config/chatom-forum.php
'moderation' => [
    'default_trust_level' => 100,     // high: existing/unseeded members post freely
    'new_member_trust_level' => null, // RESERVED, not yet wired
    'content_limits' => [
        'below_trust_level' => 10,    // members below this are subject to the caps
        'max_links' => null,          // null = no cap (disabled)
        'max_mentions' => null,       // null = no cap (disabled)
    ],
],
```

A member at or above `below_trust_level` is never capped. Over a cap → `422 message_rejected` with a machine reason (`too_many_links` / `too_many_mentions`). There is no images cap — image nodes are not in the v1 document allowlist, so validation rejects them earlier.

## Read tracking

```
POST {prefix}/forum/topics/{slug}/read   → chatom.forum.topics.read
```

Advances the viewer's **forward-only** read watermark on a topic. Membership on the topic channel is required (`ForumReadStateAuthorization::canRead`) — a non-member gets `403`.

**Body** (`MarkTopicReadRequest`) — exactly one of:

| Field | Rules | Notes |
| --- | --- | --- |
| `post_number` | `required_without:message_id, integer, min:0` | The target ordinal. |
| `message_id` | `required_without:post_number, string` | Resolved to its ordinal within the topic; an id not in the topic is `422`. |

**Response** — the effective (possibly-clamped, forward-only) watermark:

```json
{
  "channel_id": "01J...",
  "member_id": "42",
  "last_seen_post_number": 7,
  "last_read_at": "2026-06-30T10:15:00+00:00",
  "notification_level": "normal"
}
```

On the topic **list**, the watermark drives the batched `viewer_state.read` unread indicator:

```json
{ "read": { "status": "unread", "last_seen_post_number": 7, "latest_post_number": 12, "unread_count": 5 } }
```

- `latest <= watermark` → fully read → **no block** (sparse: `viewer_state` stays `null`).
- `watermark == 0` (never opened) → `status: "new-since"` (the whole topic is new).
- `0 < watermark < latest` → `status: "unread"`.
- A **muted** topic subscription → the indicator is suppressed entirely, regardless of unread count.

## Subscriptions (watch levels)

A per-viewer subscription on a topic, category or tag. Every read/write is scoped to the acting member — a member only ever touches their **own** subscriptions.

```
GET    {prefix}/forum/subscriptions   → chatom.forum.subscriptions.index
POST   {prefix}/forum/subscriptions   → chatom.forum.subscriptions.store
PUT    {prefix}/forum/subscriptions   → chatom.forum.subscriptions.update
DELETE {prefix}/forum/subscriptions   → chatom.forum.subscriptions.destroy
```

`POST` and `PUT` both **upsert** on the unique `(member, target_type, target_id)` triple — `POST` creates (`201`), `PUT` switches the level (`200`). `forum.set-subscription` validates target **existence** (`422`) and, for a topic, channel membership. `DELETE` is idempotent (removing an absent row still returns `204`).

**Body** (`SetSubscriptionRequest`):

| Field | Rules |
| --- | --- |
| `target_type` | `required`, one of `topic` \| `category` \| `tag` |
| `target_id` | `required, string` |
| `level` | `required`, one of `muted` \| `normal` \| `tracking` \| `watching` |

**Targets** — a topic's `target_id` is the topic's **channel** id; a category's is a `forum_categories` id; a tag's is a `forum_tags` id.

**Levels** — an escalating scale:

| Level | Meaning |
| --- | --- |
| `muted` | Suppress everything, **including** the unread indicator on the topic list. |
| `normal` | The default — participate / notified on direct mentions & replies only. |
| `tracking` | Surface unread / new-since, but no push notification. |
| `watching` | Notify on every new post. |

::: warning Notification delivery is deferred
This slice **persists** the level and honours `muted` on the read-path unread indicator. Notification *delivery* (fan-out, digests, push) — including the `watching` push — is a later slice.
:::

## Ranking — the feed {#ranking--the-feed}

`GET forum/topics?sort=` orders over **real, non-null, cursor-addressable columns** so the cursor is portable across PostgreSQL/MySQL/SQLite and stable across pages:

| `sort` | ORDER BY | Meaning |
| --- | --- | --- |
| `hot` | `hot_score DESC, channel_id DESC` | The default Reddit-hot feed |
| `top` | `top_score DESC, channel_id DESC` | All-time cumulative quality |
| `latest` | `updated_at DESC, channel_id DESC` | Most-recent topic activity |
| `new` | `created_at DESC, channel_id DESC` | Newest topics first |

### The reranker is the source of truth

```bash
php artisan chatom:forum:rerank [--chunk=200]
```

**No request path ever writes `hot_score`/`top_score`.** A vote or a new post only flips `forum_topics.needs_rerank` (the vote path, and the `forum.mark-rerank` stage in the transaction that stores the post); this command turns dirty (and activity-changed) topics into scores. It is:

- **The single owner of the scores** — schedulable; a queued job may also dispatch on activity as an optimisation, but correctness never depends on a running queue (the command sweeps every dirty *and* activity-changed topic).
- **Idempotent** — `HotScore` is a pure function of `(vote_score, reply_count, accepted?, created_at)`, all fixed at a moment, so re-running produces the same scores. The age term over the fixed `created_at` *is* the time decay, applied on every recompute without a mutable clock.
- **Concurrency-safe** — each `--chunk` is claimed under `FOR UPDATE SKIP LOCKED` (PostgreSQL/MySQL) in its own transaction, so parallel rerankers never rescore the same topic; the dirty set strictly shrinks each pass and the loop terminates.

The formulas (`HotScore`):

```
quality = vote_score + 1.2 · ln(1 + reply_count) + (accepted ? 2 : 0)
hot     = sign(quality) · log10(max(|quality|, 1)) + (epoch(created_at) − 1134028003) / 45000
top     = quality                                            // all-time cumulative
```

`vote_score` is the sum over the topic's posts of `(up − down)` from `forum_message_vote_stats.score`. The Reddit epoch (`1134028003`) and decay divisor (`45000`) are the canonical constants.

## Taxonomy

```
GET {prefix}/forum/categories   → chatom.forum.categories.index
GET {prefix}/forum/tags         → chatom.forum.tags.index
```

Two small, read-mostly lists (no cursor): the category tree (ordered for navigation) and the tag list.

- **Category-first security.** A category is the visibility boundary — topic visibility gates on the category ACL when a topic is *viewed*, not on listing the taxonomy itself.
- **Tags are facets.** A tag never gates who may *see* a topic.
- **Restricted tags.** Applying any `is_restricted` tag requires the `forum_topic` **`ManageTags`** grant for the author's seat role — lacking it is a `403` (an authorization failure, not a bad payload). `ForumTagRuleValidator` additionally enforces the category↔tag-group rules at create time.

## Search

```
GET {prefix}/forum/search   → chatom.forum.search
```

Full-text search over forum posts uses Forum's own read repository and requires no core `SearchDriver`. The default database projection writes `chatom_forum_search_document` synchronously in **Project** on the post's owning space connection: send/edit upsert and delete removes the document. A failed database projection rolls back the operation, including its dirty ranking mark. No network call runs in this transaction.

External indexing is separately enabled through an opt-in `SearchProjectionSink` definition and `chatom.search_projection.destination`. Project stores a durable `core.search` intent; delivery after commit retries with stable document IDs, a monotonic Forum projection sequence, generation/revision comparisons and retained delete tombstones. A reader-only `SearchDriver` cannot satisfy this sink contract.

`ForumSearchRebuilder` repairs projections from authoritative rows through `chatom:repair PRJ-FORUM-SEARCH`; it is not needed to complete a successful default database write. Repeating an unchanged repair creates no additional delivery, and hidden, deleted or private sources produce external tombstones instead of publishing their bodies.

**Changing a channel to private automatically stages external tombstones.** Setting `settings.private=true` through the channel update API (REST or `Channels::update`) stages a body-free delete for every retained upsert in the configured destination on the channel's owning connection, before commit. Each delete has a distinct source and delivery identity and a higher projection revision. A staging failure rolls back the settings update. Unchanged updates and repeated repairs create no additional delivery.

Delivery cancels unsafe pending upserts, and the sink's monotonic comparison rejects an older write that arrives after the tombstone. Delivery remains eventual: until the relay applies the tombstone, a previously accepted copy can still be read directly at the destination. This projection does not provide an authorization boundary for direct external searches; Forum reads continue to apply current owner visibility independently of the external sink.

For existing drift or host changes that bypass the channel operation (such as direct SQL/model writes), run a bounded repair for every previously indexed message ID, then deliver its tombstone:

```bash
php artisan chatom:repair PRJ-FORUM-SEARCH --space=forum --id=<message-id> --json
php artisan chatom:repair PRJ-FORUM-SEARCH --space=forum --id=<message-id> --digest=<digest-from-dry-run> --apply
php artisan chatom:relay --central
```

Run relay in the already initialized tenant context for tenant installations. The dry-run detects retained external upserts whose source is now private, hidden or missing, even when the local body matches. Apply checks current visibility and stages a higher-revision body-free tombstone. Once that intent is staged, the drift count can be zero while delivery is still pending; inspect the delivery ledger and run the relay to complete external removal. Raw database writes bypass automatic staging and require this explicit repair.

| Query param | Notes |
| --- | --- |
| `q` | The free-text term (empty allowed — a facet-only search is valid). |
| `category`, `tag` | Facet **slugs**; an unknown slug narrows to an empty page (no-match sentinel). |
| `author` | An actor identifier, matched against the denormalised `author_id`. |
| `solved` | The accepted-answer facet: `true` (solved) / `false` (unsolved) / absent (both). |
| `sort` | `recent` (default) or `relevance`. |
| `cursor`, `limit` | Cursor pagination on the `recent` path. |

**Portability is the load-bearing constraint:**

- `recent` (the default) orders over `(created_at DESC, message_id DESC)` — real, non-null, cursor-addressable columns — so it cursor-paginates stably on every driver.
- `relevance` is **PostgreSQL-only** (`ts_rank` over the tsvector) and is **not** cursor-paginated — a rank is a computed expression, not a stored column, so it degrades to a bounded top-N. On any non-pgsql driver a `relevance` request **falls back to `recent`**, so the endpoint behaves identically everywhere the tests run.

Hidden/pending posts are excluded from results (the search visibility gate); a cross-channel moderator override is a deferred follow-up.

## Operations

Every forum write is a **plugin operation** run by `Chatom\Operations\Contracts\Operations::run()` — the same runner as `message.send`. The controllers only resolve the route's records (404), build the command and run the operation; core wraps each one in its mandatory envelope (space transaction, receipt when the command carries a client key, outbox record, event dispatch). An operation has an **Authorize** stage that refuses an unauthorized actor before a single row is written, and exactly one **Persist** stage with the write itself.

| Operation | Endpoint | Authorize stage | Persist | Receipt |
| --- | --- | --- | --- | --- |
| `forum.create-topic` | `POST forum/topics` | `forum.authorize-create-topic` — `CreateTopic` grant, then category/tag resolution and the restricted-tag grant | `forum.persist-create-topic` | yes (`X-Idempotency-Key`) |
| `forum.accept-answer` | `POST forum/topics/{slug}/accept` | `forum.authorize-accept-answer` | `forum.persist-accept-answer` | — |
| `forum.cast-vote` | `POST forum/messages/{id}/vote` | `forum.authorize-vote` | `forum.persist-cast-vote` | — (a same-value vote is an unchanged run) |
| `forum.flag-post` | `POST forum/messages/{id}/flag` | `forum.authorize-moderation` — membership | `forum.persist-flag-post` | — |
| `forum.hide-post` | `POST forum/messages/{id}/hide` | `forum.authorize-moderation` — `DeleteAnyMessage` | `forum.persist-hide-post` | — |
| `forum.restore-post` | `POST forum/messages/{id}/restore` | `forum.authorize-moderation` — `DeleteAnyMessage` | `forum.persist-restore-post` | — |
| `forum.resolve-flag` | `POST forum/flags/{id}/resolve` | `forum.authorize-moderation` — `DeleteAnyMessage` | `forum.persist-resolve-flag` | — |
| `forum.set-subscription` | `POST`/`PUT forum/subscriptions` | `forum.authorize-subscription` — target exists, topic membership | `forum.persist-set-subscription` | — |
| `forum.delete-subscription` | `DELETE forum/subscriptions` | `forum.authorize-subscription` — own row only | `forum.persist-delete-subscription` | — |
| `forum.mark-read` | `POST forum/topics/{slug}/read` | `forum.authorize-read` — membership | `forum.persist-mark-read` | — |

Every Authorize stage first checks that the actor named in the command is the actor the operation runs as, so `Operations::run()` cannot be used to act as someone else. Hide and restore re-check the `DeleteAnyMessage` grant on the locked post inside the transaction. Accept, hide and restore commit a local audit intent in Record through `forum.record-audit` when audit is enabled. Cross-database destination delivery stays eventual and retryable. The [audit matrix](/packages/forum/audit) lists the durable record, the intent, the event and the telemetry.

See the compiled stages with:

```sh
php artisan chatom:pipelines forum.create-topic
```

## See also

- [Channels & messages](/concepts/channels-and-messages) — the channel-type framework the forum is built on.
- [Members, roles & grants](/concepts/members-and-grants) — the `ChannelAction` grants the forum matrix uses.
- [Spaces](/concepts/spaces) — the per-space table isolation the forum runs on.
- [Per-viewer projection](/concepts/per-viewer-projection) — the `viewer_state` overlay the topic + post reads carry.
- [Events & console commands](/reference/events-and-commands) — `chatom:forum:rerank` and the lifecycle listeners.

## Query to index

Which index serves which query, for the tables this package owns. The full list lives in [Query to index](/reference/data-model#query-to-index).

| Query | Table | Index |
| --- | --- | --- |
| Forum hot and top feed | `topics` | `hot_key_idx`, `top_key_idx` |
| Forum search within a channel | `search_document` | `recent_idx` |

### Read watermark storage

New mark-read operations store the selected post's immutable `(created_at, id)` cursor as well as its display ordinal. Unread counts compare visible posts after that cursor, so hiding or deleting an earlier read post does not mark later posts read. Older stored ordinal-only watermarks retain their prior interpretation until the viewer explicitly marks the topic read again; a removed historical prefix cannot be reconstructed from an ordinal alone.
