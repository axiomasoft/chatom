/**
 * Domain types for the chatom/forum REST surface.
 *
 * Every shape mirrors a JsonResource / request contract of the PHP `chatom/forum`
 * package (`packages/forum/src/Http/Resources/*` and `.../Http/Requests/*`), verified
 * field-by-field. Names and nullability are EXACT — do not drift from the wire. Where a
 * forum endpoint reuses a core shape (a topic's posts are core `MessageResource`s, a
 * hide/restore/accept returns a core `Message`/topic), the type is re-exported from
 * `@axiomasoft/chatom` rather than redefined here.
 */

import type {
  ChannelId,
  MessageDocument,
  CursorPage,
  Message,
  MessageAttachmentInput,
  MessageId,
  UserId,
} from "@axiomasoft/chatom";

// ---------------------------------------------------------------------------
// Identifiers
// ---------------------------------------------------------------------------

/** A forum category id (string on the wire). */
export type ForumCategoryId = string;
/** A forum tag id (string on the wire). */
export type ForumTagId = string;
/** A forum flag id (string on the wire). */
export type ForumFlagId = string;
/** A forum subscription id (string on the wire). */
export type ForumSubscriptionId = string;
/**
 * A topic slug — derived from the title server-side, addresses a topic in the URL
 * (`forum/topics/{slug}`).
 */
export type TopicSlug = string;

// ---------------------------------------------------------------------------
// Enums (string unions mirroring the PHP backed enums)
// ---------------------------------------------------------------------------

/**
 * `Chatom\Forum\Ranking\Enums\ForumFeedSort` — the topic-list feed order behind
 * `GET forum/topics?sort=`. Absent/unknown keeps the default (newest-first).
 */
export type ForumFeedSort = "hot" | "top" | "latest" | "new";

/**
 * `Chatom\Forum\Search\Enums\ForumSearchSort` — the search order behind
 * `GET forum/search?sort=`. Defaults to the cursor-safe `recent`.
 */
export type ForumSearchSort = "recent" | "relevance";

/**
 * `Chatom\Forum\Subscriptions\Enums\ForumSubscriptionTarget` — what a subscription
 * watches. `target_id` is: the topic's CHANNEL id (topic), a category id (category),
 * or a tag id (tag).
 */
export type ForumSubscriptionTarget = "topic" | "category" | "tag";

/**
 * `Chatom\Forum\Subscriptions\Enums\ForumSubscriptionLevel` — the escalating watch
 * level. `muted` also suppresses the unread indicator on the topic list.
 */
export type ForumSubscriptionLevel =
  | "muted"
  | "normal"
  | "tracking"
  | "watching";

/** The read status carried in a topic's `viewer_state.read` (never a stored value). */
export type ForumReadStatus = "unread" | "new-since";

/** The signed value of a forum vote: +1 (up), -1 (down), 0 (clear/none). */
export type ForumVoteValue = 1 | -1 | 0;

// ---------------------------------------------------------------------------
// Viewer state (per-viewer, sparse — never on a cached shared resource)
// ---------------------------------------------------------------------------

/**
 * The per-viewer forum vote state merged under a post's `viewer_state.vote`
 * (`ForumTopicController::mergeVoteState`). Present ONLY when the viewer has actually
 * voted — a non-voter contributes no block. The SHARED aggregate rides on
 * {@link ForumPostExtra.vote}, never here.
 */
export interface ForumPostViewerVote {
  /** The viewer's own ballot: +1 (up) or -1 (down). Never 0 — a cleared vote drops the block. */
  myVote: 1 | -1;
}

/**
 * A forum post's `viewer_state` — the viewer-scoped, sparse projection that rides on
 * a core `MessageResource` (alongside `own_reactions` + extension state). `vote` is
 * present only when the viewer has voted. Widened with an index signature so core's
 * own viewer_state keys (e.g. `own_reactions`) still type on the same object.
 */
export interface ForumPostViewerState {
  vote?: ForumPostViewerVote;
  [key: string]: unknown;
}

/**
 * The `read` block of a topic's `viewer_state` (`ForumTopicViewerState::forTopic`).
 * The whole `viewer_state` is SPARSE: absent when there is nothing unread or the topic
 * is muted — so a viewer with no unread contributes no block, correct per DISTINCT
 * viewer.
 */
export interface ForumTopicReadIndicator {
  status: ForumReadStatus;
  last_seen_post_number: number;
  latest_post_number: number;
  unread_count: number;
}

/** A topic's per-viewer `viewer_state` block (only the read indicator in this slice). */
export interface ForumTopicViewerState {
  read: ForumTopicReadIndicator;
}

// ---------------------------------------------------------------------------
// Post extras (SHARED aggregate — rides on MessageResource `extra`)
// ---------------------------------------------------------------------------

/**
 * The SHARED forum vote aggregate exposed under a post's `extra.vote`
 * (`ForumPostVote::extra`), all-zero when the post has no votes. Batch-loaded, never
 * carries the viewer's own ballot (that is {@link ForumPostViewerVote}).
 */
export interface ForumPostVoteAggregate {
  score: number;
  up_count: number;
  down_count: number;
}

/**
 * The forum space-extras block a post carries under `MessageResource.extra`
 * (`ForumPostVote::extra` + `ForumPostAccepted::extra`): the shared vote aggregate and
 * the accepted-answer flag. Widened so a space that enriches `extra` further still
 * types.
 */
export interface ForumPostExtra {
  vote: ForumPostVoteAggregate;
  /** True only for the single post the topic marked as its accepted answer. */
  is_accepted: boolean;
  [key: string]: unknown;
}

/**
 * A forum POST — a core {@link Message} narrowed so its forum-specific `extra`
 * (shared vote aggregate + `is_accepted`) and `viewer_state` (the viewer's own ballot)
 * are typed. Everything else (id, body, content document, reactions, …) is the core
 * message shape, unchanged.
 */
export type ForumPost = Omit<Message, "extra"> & {
  extra: ForumPostExtra | null;
  /** The viewer-scoped, sparse projection (vote ballot + core own_reactions). */
  viewer_state?: ForumPostViewerState | null;
};

// ---------------------------------------------------------------------------
// Resource shapes (read transformations returned by the API)
// ---------------------------------------------------------------------------

/** Mirror of `ForumCategoryResource` — the taxonomy security/IA boundary. */
export interface ForumCategory {
  id: ForumCategoryId;
  parent_id: ForumCategoryId | null;
  slug: string;
  title: string;
  position: number;
  config: Record<string, unknown> | null;
  created_at: string | null;
  updated_at: string | null;
}

/**
 * Mirror of `ForumTagResource` — a cross-cutting facet, NOT a security boundary.
 * `is_restricted` gates only APPLYING the tag (manage-tags grant), never who may SEE a
 * topic carrying it.
 */
export interface ForumTag {
  id: ForumTagId;
  parent_id: ForumTagId | null;
  slug: string;
  title: string;
  type: string;
  is_restricted: boolean;
  created_at: string | null;
  updated_at: string | null;
}

/**
 * Mirror of `ForumTopicResource`. The post list is NOT embedded here — {@link getTopic}
 * returns it alongside as a separate cursor-paginated collection ({@link ForumTopicView}).
 * `viewer_state` is SPARSE (see {@link ForumTopicViewerState}). `tags` is present only
 * when eager-loaded (the topic list loads it; the single-topic read may not).
 */
export interface ForumTopic {
  channel_id: ChannelId;
  slug: TopicSlug;
  first_message_id: MessageId | null;
  accepted_message_id: MessageId | null;
  accepted_at: string | null;
  accepted_by_member_id: string | null;
  forum_mode: string;
  sort_mode: string;
  view_count: number;
  pinned_at: string | null;
  closed_at: string | null;
  category_id: ForumCategoryId | null;
  hot_score: number | null;
  top_score: number | null;
  needs_rerank: boolean;
  score_updated_at: string | null;
  seo_meta: Record<string, unknown> | null;
  tags?: ForumTag[];
  created_at: string | null;
  updated_at: string | null;
  /** The acting viewer's unread indicator — omitted when nothing unread / muted. */
  viewer_state?: ForumTopicViewerState | null;
}

/**
 * Mirror of `ForumFlagResource`. Serves both the flag-created response and the
 * moderation queue list. `resolved_at`/`resolved_by_member_id` are null while OPEN.
 */
export interface ForumFlag {
  id: ForumFlagId;
  message_id: MessageId;
  flagger_member_id: string;
  reason: string;
  resolved_at: string | null;
  resolved_by_member_id: string | null;
  created_at: string | null;
  updated_at: string | null;
}

/**
 * Mirror of `ForumSubscriptionResource`. Per-viewer object; `target_id` meaning depends
 * on `target_type` (see {@link ForumSubscriptionTarget}).
 */
export interface ForumSubscription {
  id: ForumSubscriptionId;
  member_id: string;
  target_type: ForumSubscriptionTarget;
  target_id: string;
  level: ForumSubscriptionLevel;
  created_at: string | null;
  updated_at: string | null;
}

/**
 * Mirror of `ForumTopicReadStateResource` — the response of {@link markRead}. The
 * effective (possibly-clamped, forward-only) watermark the client reconciles against.
 */
export interface ForumTopicReadState {
  channel_id: ChannelId;
  member_id: string;
  last_seen_post_number: number;
  last_read_at: string | null;
  notification_level: string;
}

/**
 * Mirror of `ForumSearchResultResource` — one search hit: the post ref, topic-context
 * facets (category, accepted) and a bounded plain-text snippet. `is_accepted` reflects
 * the topic's CURRENT accepted answer.
 */
export interface ForumSearchResult {
  message_id: MessageId;
  channel_id: ChannelId;
  category_id: ForumCategoryId | null;
  author_id: UserId;
  is_accepted: boolean;
  snippet: string;
  created_at: string | null;
}

/**
 * The per-viewer vote projection returned by {@link vote}
 * (`ForumVoteProjection::toArray`, wrapped in `{ vote }` by `ForumVoteController`): the
 * viewer's own ballot paired with the shared aggregate, in one reconcile-friendly shape.
 * Note the mixed casing — `myVote` is camelCase, the aggregate keys snake_case, EXACTLY
 * as the PHP `toArray()` emits.
 */
export interface ForumVoteProjection {
  myVote: ForumVoteValue;
  score: number;
  up_count: number;
  down_count: number;
}

// ---------------------------------------------------------------------------
// Response envelopes
// ---------------------------------------------------------------------------

/**
 * The `GET forum/topics/{slug}` envelope — a {@link ForumTopic} with the flat post list
 * nested under `posts` as a FULL cursor-paginated collection (data + meta/links), so
 * `posts.meta.next_cursor` pages the thread. The server builds this via
 * `ForumTopicResource::additional(['posts' => envelope])`, so the topic fields sit at
 * the top level next to `posts`.
 */
export type ForumTopicView = ForumTopic & {
  posts: CursorPage<ForumPost>;
};

/**
 * A bare `{ data }` collection (no cursor) — the shape Laravel's `Resource::collection`
 * emits for a NON-paginated collection. Used by the taxonomy and subscription lists.
 */
export interface DataCollection<T> {
  data: T[];
}

// ---------------------------------------------------------------------------
// Request payloads (write contracts) — snake_case, mirroring the FormRequests
// ---------------------------------------------------------------------------

/**
 * Body of `POST forum/topics` (`CreateTopicRequest`). The first post mirrors a message
 * send: a structured `content` document OR a plain `body` string — at least one is
 * required. The slug is DERIVED from the title server-side, never sent. `forum_mode`,
 * `category` and `tags` are optional facets.
 */
export interface CreateTopicInput {
  title: string;
  /** A plain-text first post. Required unless `content` is present. */
  body?: string | null;
  /** A structured first-post document. Required unless `body` is present. */
  content?: MessageDocument | Record<string, unknown> | null;
  forum_mode?: string | null;
  /** The placement category slug (the visibility boundary), or null for root. */
  category?: string | null;
  /** Facet tag slugs to apply. Tags never change visibility. */
  tags?: string[];
}

/**
 * Body of a forum REPLY. A reply is a CORE message send to the topic's channel
 * (`POST channels/{channelId}/messages`) with the forum space — the forum has no reply
 * endpoint of its own. Mirrors the core `SendMessageInput` fields the forum uses.
 */
export interface ForumReplyInput {
  /** Required unless at least one attachment is present. */
  body?: string | null;
  reply_to_id?: string | null;
  parent_id?: string | null;
  client_message_id?: string | null;
  silent?: boolean;
  mentions?: UserId[];
  attachments?: MessageAttachmentInput[];
  extra_data?: Record<string, unknown>;
}

/** Body of `POST forum/messages/{id}/vote` (`CastVoteRequest`). */
export interface CastVoteInput {
  value: ForumVoteValue;
}

/** Body of `POST forum/topics/{slug}/accept` (`AcceptAnswerRequest`). */
export interface AcceptAnswerInput {
  message_id: MessageId;
}

/** Body of `POST forum/messages/{id}/flag` (`FlagPostRequest`). */
export interface FlagPostInput {
  reason: string;
}

/**
 * Body of `POST forum/messages/{id}/hide` (`HidePostRequest`). Revision is
 * required; reason and note only feed the audit row.
 */
export interface HidePostInput {
  revision: number;
  reason_code?: string | null;
  note?: string | null;
}

/** Body of `POST forum/messages/{id}/restore` (`RestorePostRequest`). */
export interface RestorePostInput {
  revision: number;
}

/**
 * Body of `POST forum/topics/{slug}/read` (`MarkTopicReadRequest`). EXACTLY one of
 * `post_number` / `message_id` is required — the target watermark position.
 */
export interface MarkTopicReadInput {
  post_number?: number;
  message_id?: MessageId;
}

/**
 * Body of `POST`/`PUT forum/subscriptions` (`SetSubscriptionRequest`). POST creates
 * (201), PUT switches the level (200) — both upsert on the (member, target) key.
 */
export interface SetSubscriptionInput {
  target_type: ForumSubscriptionTarget;
  target_id: string;
  level: ForumSubscriptionLevel;
}

/**
 * Body of `DELETE forum/subscriptions` (`DeleteSubscriptionRequest`). Identifies which
 * subscription to remove; `level` is irrelevant to a delete. Idempotent (204 even when
 * absent).
 */
export interface DeleteSubscriptionInput {
  target_type: ForumSubscriptionTarget;
  target_id: string;
}
