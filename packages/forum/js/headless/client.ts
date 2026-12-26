/**
 * `ForumClient` — the typed, framework-agnostic REST client over the chatom/forum
 * surface (topics, votes, moderation, subscriptions, taxonomy, search), mounted under
 * the SAME prefix as core (`api/v1/chatom`, routes under `forum/*`). One method per
 * documented endpoint, cursor-aware list reads, snake_case wire bodies mirroring the
 * FormRequests.
 *
 * It reuses `@axiomasoft/chatom`'s transport (`HttpClient`, auth, cursor envelope, typed
 * `ChatomApiError`) verbatim — no fetch/auth/pagination is reinvented here. A REPLY is a
 * CORE message send (the forum has no reply endpoint): the client posts to
 * `channels/{id}/messages` with the forum space selector so the send lands in the
 * forum's isolated schema.
 *
 * Pure client: no framework, UI, store, realtime or optimistic layer.
 */

import {
  ChatomApiError,
  HttpClient,
  type AuthHeaders,
  type ChannelId,
  type ChatomClient,
  type CursorPage,
  type FetchLike,
  type HeaderRecord,
  type MessageId,
  type UserId,
} from "@axiomasoft/chatom";
import type {
  AcceptAnswerInput,
  CastVoteInput,
  CreateTopicInput,
  DataCollection,
  DeleteSubscriptionInput,
  FlagPostInput,
  ForumCategory,
  ForumFeedSort,
  ForumFlag,
  ForumFlagId,
  ForumPost,
  ForumReplyInput,
  ForumSearchResult,
  ForumSearchSort,
  ForumSubscription,
  ForumTag,
  ForumTopic,
  ForumTopicReadState,
  ForumTopicView,
  ForumVoteProjection,
  HidePostInput,
  RestorePostInput,
  MarkTopicReadInput,
  SetSubscriptionInput,
  TopicSlug,
} from "./types.js";

/**
 * The default forum space selector. The forum server pins its own space by config and
 * ignores `?space=` on forum routes, but a REPLY is a CORE message send that DOES honor
 * `?space=`, so the client threads this into the reply so it lands in the forum schema.
 * Override via {@link ForumClientOptions.space} if the host renamed `config('forum.space')`.
 */
export const DEFAULT_FORUM_SPACE = "forum";

/** Construction options for {@link ForumClient}. */
export interface ForumClientOptions {
  /**
   * Optional shared {@link ChatomClient}. When provided, its HTTP transport
   * (base URL, auth, credentials, interceptors, `spaceTransport`) and default
   * space are reused directly instead of constructing a separate `HttpClient`.
   */
  client?: ChatomClient;
  /**
   * Full base URL including the shared route prefix, e.g.
   * `https://app.test/api/v1/chatom`. Forum routes live under `forum/*` beneath it.
   * Required when `client` is not provided.
   */
  baseUrl?: string;
  /**
   * Auth headers — a static record or a (possibly async) factory. Scheme-agnostic:
   * a Bearer token, the `X-Chatom-Actor` header, or both.
   */
  auth?: AuthHeaders;
  /** Extra static headers sent on every request. */
  headers?: HeaderRecord;
  /** Injected fetch (tests / SSR / Node < 18). Defaults to the global. */
  fetch?: FetchLike;
  /**
   * The forum space selector threaded into a REPLY (a core message send). Defaults to
   * the shared client's space (if configured) or {@link DEFAULT_FORUM_SPACE}. Set this
   * if the host renamed `config('forum.space')`.
   */
  space?: string;
}

/** Shared cursor-pagination options for list reads. */
export interface ForumPageOptions {
  cursor?: string;
  limit?: number;
  signal?: AbortSignal;
}

/** Options for {@link ForumClient.listTopics}. */
export interface ListTopicsOptions extends ForumPageOptions {
  sort?: ForumFeedSort;
  /** Filter by category SLUG (an unknown slug yields an empty page). */
  category?: string;
  /** Filter by tag SLUG (an unknown slug yields an empty page). */
  tag?: string;
}

/** Options for {@link ForumClient.getTopic} (cursor into the post list). */
export type GetTopicOptions = ForumPageOptions;

/** Options for {@link ForumClient.search}. */
export interface SearchOptions extends ForumPageOptions {
  /** Free-text term (empty/absent → a facet-only search). */
  q?: string;
  /** Category SLUG facet. */
  category?: string;
  /** Tag SLUG facet. */
  tag?: string;
  /** Author id facet (matched against the denormalised author_id). */
  author?: UserId;
  /** Accepted-answer facet: true (solved), false (unsolved), omit for both. */
  solved?: boolean;
  sort?: ForumSearchSort;
}

/** Options carrying only an abort signal. */
export interface AbortOptions {
  signal?: AbortSignal;
}

export class ForumClient {
  private readonly http: HttpClient;
  private readonly forumSpace: string;

  constructor(options: ForumClientOptions) {
    if (options.client) {
      this.http = options.client.context.http;
    } else {
      if (!options.baseUrl) {
        throw new Error("ForumClient requires either `client` or `baseUrl`.");
      }
      this.http = new HttpClient({
        baseUrl: options.baseUrl,
        ...(options.auth !== undefined ? { auth: options.auth } : {}),
        ...(options.headers !== undefined ? { headers: options.headers } : {}),
        ...(options.fetch !== undefined ? { fetch: options.fetch } : {}),
      });
    }
    this.forumSpace = options.space ?? options.client?.context.space() ?? DEFAULT_FORUM_SPACE;
  }

  // -------------------------------------------------------------------------
  // Topics
  // -------------------------------------------------------------------------

  /**
   * `GET forum/topics` — the filtered, sorted, cursor-paginated topic list.
   * `sort`/`category`/`tag` narrow WHICH topics appear (never their visibility).
   */
  listTopics(options: ListTopicsOptions = {}): Promise<CursorPage<ForumTopic>> {
    return this.http.request<CursorPage<ForumTopic>>("GET", "/forum/topics", {
      query: {
        sort: options.sort,
        category: options.category,
        tag: options.tag,
        cursor: options.cursor,
        limit: options.limit,
      },
      ...sig(options.signal),
    });
  }

  /**
   * `POST forum/topics` — open a topic (`201`). The first post is a structured
   * `content` document OR a plain `body`; the slug is derived from the title
   * server-side. Returns the created {@link ForumTopic}.
   */
  createTopic(
    input: CreateTopicInput,
    options: AbortOptions = {},
  ): Promise<ForumTopic> {
    return resource<ForumTopic>(this.http, "POST", "/forum/topics", {
      body: input,
      ...sig(options.signal),
    });
  }

  /**
   * `GET forum/topics/{slug}` — a topic plus its flat, cursor-paginated post list.
   * The topic fields sit at the top level; the posts envelope (data + cursor meta) is
   * nested under `posts`, so `result.posts.meta.next_cursor` pages the thread.
   */
  async getTopic(
    slug: TopicSlug,
    options: GetTopicOptions = {},
  ): Promise<ForumTopicView> {
    const result = await this.http.request<ForumTopicView | { data: ForumTopic; posts: ForumTopicView["posts"] }>(
      "GET",
      `/forum/topics/${enc(slug)}`,
      {
        query: { cursor: options.cursor, limit: options.limit },
        ...sig(options.signal),
      },
    );
    return "data" in result ? { ...result.data, posts: result.posts } : result;
  }

  /**
   * Post a REPLY to a topic. This is a CORE message send to the topic's channel
   * (`POST channels/{channelId}/messages`) with the forum space — the forum exposes no
   * reply endpoint. `channelId` is the topic's `channel_id`. Returns the created
   * {@link ForumPost} (a core message with the forum `extra`/`viewer_state`).
   */
  reply(
    channelId: ChannelId,
    input: ForumReplyInput,
    options: AbortOptions = {},
  ): Promise<ForumPost> {
    return resource<ForumPost>(
      this.http,
      "POST",
      `/channels/${enc(channelId)}/messages`,
      {
        body: input,
        query: { space: this.forumSpace },
        ...sig(options.signal),
      },
    );
  }

  /**
   * `POST forum/topics/{slug}/accept` — mark a post as the topic's accepted answer.
   * Idempotent: re-accepting re-stamps, accepting another switches the pointer. Returns
   * the updated {@link ForumTopic}.
   */
  accept(
    slug: TopicSlug,
    messageId: MessageId,
    options: AbortOptions = {},
  ): Promise<ForumTopic> {
    const input: AcceptAnswerInput = { message_id: messageId };
    return resource<ForumTopic>(
      this.http,
      "POST",
      `/forum/topics/${enc(slug)}/accept`,
      { body: input, ...sig(options.signal) },
    );
  }

  // -------------------------------------------------------------------------
  // Votes
  // -------------------------------------------------------------------------

  /**
   * `POST forum/messages/{id}/vote` — cast (+1/-1) or clear (0) the actor's vote.
   * Returns the per-viewer {@link ForumVoteProjection} (`{ myVote, score, up_count,
   * down_count }`), unwrapped from the endpoint's `{ vote }` envelope.
   */
  async vote(
    messageId: MessageId,
    value: CastVoteInput["value"],
    options: AbortOptions = {},
  ): Promise<ForumVoteProjection> {
    const input: CastVoteInput = { value };
    const { vote } = await this.http.request<{ vote: ForumVoteProjection }>(
      "POST",
      `/forum/messages/${enc(messageId)}/vote`,
      { body: input, ...sig(options.signal) },
    );
    return vote;
  }

  // -------------------------------------------------------------------------
  // Moderation
  // -------------------------------------------------------------------------

  /**
   * `POST forum/messages/{id}/flag` — flag (report) a post (`201`). Any topic member
   * may flag once; a repeat is an idempotent refresh. Returns the {@link ForumFlag}.
   */
  flag(
    messageId: MessageId,
    reason: string,
    options: AbortOptions = {},
  ): Promise<ForumFlag> {
    const input: FlagPostInput = { reason };
    return resource<ForumFlag>(
      this.http,
      "POST",
      `/forum/messages/${enc(messageId)}/flag`,
      { body: input, ...sig(options.signal) },
    );
  }

  /**
   * `POST forum/messages/{id}/hide` — moderator hide (grant-gated). Optional
   * `revision` guards against concurrent edits. Optional `reason_code`/`note`
   * feed the audit row. Returns the updated {@link ForumPost}.
   */
  hide(
    messageId: MessageId,
    input: HidePostInput,
    options: AbortOptions = {},
  ): Promise<ForumPost> {
    return resource<ForumPost>(
      this.http,
      "POST",
      `/forum/messages/${enc(messageId)}/hide`,
      { body: input, ...sig(options.signal) },
    );
  }

  /**
   * `POST forum/messages/{id}/restore` — moderator restore of a hidden post
   * (grant-gated). Requires the current revision and reverts to the pre-hide
   * status. Returns the updated {@link ForumPost}.
   */
  restore(
    messageId: MessageId,
    input: RestorePostInput,
    options: AbortOptions = {},
  ): Promise<ForumPost> {
    return resource<ForumPost>(
      this.http,
      "POST",
      `/forum/messages/${enc(messageId)}/restore`,
      { body: input, ...sig(options.signal) },
    );
  }

  /**
   * `GET forum/topics/{slug}/flags` — the still-open flag queue for a topic
   * (moderator read), cursor-paginated.
   */
  listFlags(
    slug: TopicSlug,
    options: ForumPageOptions = {},
  ): Promise<CursorPage<ForumFlag>> {
    return this.http.request<CursorPage<ForumFlag>>(
      "GET",
      `/forum/topics/${enc(slug)}/flags`,
      {
        query: { cursor: options.cursor, limit: options.limit },
        ...sig(options.signal),
      },
    );
  }

  /**
   * `POST forum/flags/{id}/resolve` — mark a single open flag resolved (`204`,
   * grant-gated). An already-resolved flag is a `422`.
   */
  async resolveFlag(
    flagId: ForumFlagId,
    options: AbortOptions = {},
  ): Promise<void> {
    await this.http.request<undefined>(
      "POST",
      `/forum/flags/${enc(flagId)}/resolve`,
      { ...sig(options.signal) },
    );
  }

  // -------------------------------------------------------------------------
  // Read state
  // -------------------------------------------------------------------------

  /**
   * `POST forum/topics/{slug}/read` — advance the viewer's forward-only read watermark.
   * Pass EXACTLY one of `post_number` / `message_id`. Returns the effective
   * (possibly-clamped) {@link ForumTopicReadState}.
   */
  markRead(
    slug: TopicSlug,
    input: MarkTopicReadInput,
    options: AbortOptions = {},
  ): Promise<ForumTopicReadState> {
    return resource<ForumTopicReadState>(
      this.http,
      "POST",
      `/forum/topics/${enc(slug)}/read`,
      { body: input, ...sig(options.signal) },
    );
  }

  // -------------------------------------------------------------------------
  // Subscriptions
  // -------------------------------------------------------------------------

  /**
   * `GET forum/subscriptions` — the acting viewer's own subscriptions, newest first.
   * A bare `{ data }` collection (not cursor-paginated).
   */
  async listSubscriptions(
    options: AbortOptions = {},
  ): Promise<ForumSubscription[]> {
    const result = await this.http.request<DataCollection<ForumSubscription>>(
      "GET",
      "/forum/subscriptions",
      { ...sig(options.signal) },
    );
    return result.data;
  }

  /**
   * `POST forum/subscriptions` — create the viewer's subscription on a target (`201`).
   * An idempotent upsert on the (member, target) key; use {@link updateSubscription}
   * (PUT) to switch the level with a `200`.
   */
  createSubscription(
    input: SetSubscriptionInput,
    options: AbortOptions = {},
  ): Promise<ForumSubscription> {
    return resource<ForumSubscription>(
      this.http,
      "POST",
      "/forum/subscriptions",
      { body: input, ...sig(options.signal) },
    );
  }

  /**
   * `PUT forum/subscriptions` — switch the viewer's watch level on a target (`200`).
   * The same idempotent upsert as {@link createSubscription}, via PUT.
   */
  updateSubscription(
    input: SetSubscriptionInput,
    options: AbortOptions = {},
  ): Promise<ForumSubscription> {
    return resource<ForumSubscription>(
      this.http,
      "PUT",
      "/forum/subscriptions",
      { body: input, ...sig(options.signal) },
    );
  }

  /**
   * `DELETE forum/subscriptions` — remove the viewer's subscription on a target
   * (`204`). Idempotent: removing an absent subscription still resolves.
   */
  async deleteSubscription(
    input: DeleteSubscriptionInput,
    options: AbortOptions = {},
  ): Promise<void> {
    await this.http.request<undefined>("DELETE", "/forum/subscriptions", {
      body: input,
      ...sig(options.signal),
    });
  }

  // -------------------------------------------------------------------------
  // Taxonomy
  // -------------------------------------------------------------------------

  /**
   * `GET forum/categories` — the category tree, ordered for navigation. A bare
   * `{ data }` collection (not cursor-paginated).
   */
  async listCategories(options: AbortOptions = {}): Promise<ForumCategory[]> {
    const result = await this.http.request<DataCollection<ForumCategory>>(
      "GET",
      "/forum/categories",
      { ...sig(options.signal) },
    );
    return result.data;
  }

  /**
   * `GET forum/tags` — the tag list. A bare `{ data }` collection (not
   * cursor-paginated).
   */
  async listTags(options: AbortOptions = {}): Promise<ForumTag[]> {
    const result = await this.http.request<DataCollection<ForumTag>>(
      "GET",
      "/forum/tags",
      { ...sig(options.signal) },
    );
    return result.data;
  }

  // -------------------------------------------------------------------------
  // Search
  // -------------------------------------------------------------------------

  /**
   * `GET forum/search` — full-text search over posts with category/tag/author/solved
   * facets. The default `recent` sort is cursor-paginated (`meta.next_cursor` pages);
   * a `relevance` request on PostgreSQL returns a bounded top-N (no cursor) and falls
   * back to `recent` elsewhere — both render as the same `{ data, ... }` envelope.
   */
  search(
    options: SearchOptions = {},
  ): Promise<CursorPage<ForumSearchResult>> {
    return this.http.request<CursorPage<ForumSearchResult>>(
      "GET",
      "/forum/search",
      {
        query: {
          q: options.q,
          category: options.category,
          tag: options.tag,
          author: options.author,
          solved: options.solved,
          sort: options.sort,
          cursor: options.cursor,
          limit: options.limit,
        },
        ...sig(options.signal),
      },
    );
  }
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** Decode Laravel resource responses while retaining hosts with unwrapped resources. */
async function resource<T>(http: HttpClient, ...args: Parameters<HttpClient["request"]>): Promise<T> {
  const result: unknown = await http.request(...args);
  return result !== null && typeof result === "object" && "data" in result ? result.data as T : result as T;
}

/** Percent-encode a path segment (ids/slugs are opaque strings). */
function enc(segment: string): string {
  return encodeURIComponent(segment);
}

/** Spread an abort signal into request options only when present. */
function sig(signal: AbortSignal | undefined): { signal?: AbortSignal } {
  return signal !== undefined ? { signal } : {};
}

export { ChatomApiError };
