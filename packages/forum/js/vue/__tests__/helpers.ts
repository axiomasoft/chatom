/**
 * Test harness for the `@axiomasoft/chatom-forum/vue` layer. Mirrors how `@axiomasoft/chatom/vue` stubs
 * the client: a real {@link ForumClient} over an injectable, queue-driven fetch
 * (the F1 client helper), so component/composable tests drive the SHIPPED client
 * (transport, cursor envelope, `{ vote }` unwrap) — not a hand-rolled fake — while
 * still asserting the exact route/verb/body.
 */

import { ForumClient } from "../../core/client.js";
import type {
  ForumPost,
  ForumTopic,
  ForumTopicView,
} from "../../core/types.js";
import type { FetchLike } from "@axiomasoft/chatom";

export const BASE = "https://app.test/api/v1/chatom";

/** A queued response the fake fetch returns, in order. */
export interface QueuedResponse {
  status?: number;
  json?: unknown;
}

export interface CapturedRequest {
  url: string;
  method: string;
  body: Record<string, unknown>;
}

export interface FakeFetch {
  fetch: FetchLike;
  calls: CapturedRequest[];
}

/** Build an injectable fetch returning the queued responses in order. */
export function makeFetch(responses: QueuedResponse[]): FakeFetch {
  const calls: CapturedRequest[] = [];
  let index = 0;

  const fetch: FetchLike =  (url, init) => {

    let body: Record<string, unknown> = {};
    if (typeof init?.body === "string") {
      try {
        body = JSON.parse(init.body) as Record<string, unknown>;
      } catch {
        body = {};
      }
    }
    calls.push({
      url,
      method: (init?.method ?? "GET").toUpperCase(),
      body,
    });

    const queued = responses[index] ?? {};
    index += 1;
    const status = queued.status ?? 200;
    const text = queued.json !== undefined ? JSON.stringify(queued.json) : "";
    return Promise.resolve(new Response(text === "" ? null : text, {
      status,
      headers: { "Content-Type": "application/json" },
    }));
  };

  return { fetch, calls };
}

/** Wire a real {@link ForumClient} on the given fetch. */
export function makeForum(fetch: FetchLike): ForumClient {
  return new ForumClient({ baseUrl: BASE, fetch });
}

/** A Laravel cursor page envelope with the given `data` + next cursor. */
export function page(data: unknown[], nextCursor: string | null = null) {
  return {
    data,
    links: { first: null, last: null, prev: null, next: null },
    meta: {
      path: "",
      per_page: 20,
      next_cursor: nextCursor,
      prev_cursor: null,
    },
  };
}

/** A bare `{ data }` non-paginated collection (taxonomy/subscriptions). */
export function collection(data: unknown[]) {
  return { data };
}

/** A `ForumTopic` with sensible defaults; override what a test needs. */
export function topic(over: Partial<ForumTopic> = {}): ForumTopic {
  return {
    channel_id: "01C",
    slug: "hello-world",
    first_message_id: "m-1",
    accepted_message_id: null,
    accepted_at: null,
    accepted_by: null,
    hot_rank_key: "0",
    top_rank_key: "0",
    ranking_mode: "live",
    viewer_state: null,
    forum_mode: "flat",
    sort_mode: "latest",
    view_count: 0,
    pinned_at: null,
    closed_at: null,
    category_id: null,
    hot_score: null,
    top_score: null,
    needs_rerank: false,
    score_updated_at: null,
    seo_meta: { title: "Hello world" },
    created_at: "2026-06-30T10:00:00.000Z",
    updated_at: "2026-01-01T00:00:00Z",
    ...over,
  };
}

/** A `ForumPost` (core message + forum extra/viewer_state) with defaults. */
export function post(over: Partial<ForumPost> & { id: string }): ForumPost {
  return {
    content: null,
    nodes: [],
    position: 0,
    revision: 1,

    channel_id: "01C",
    sender: { type: "user", id: "u-1" },
    type: "regular",
    status: "sent",
    body: "a post body",
    silent: false,
    reply_to_id: null,
    parent_id: null,
    reply_count: 0,
    reaction_summary: null,
    client_message_id: null,
    extra_data: null,
    edited_at: null,
    created_at: "2026-06-30T10:00:00.000Z",
    updated_at: "2026-01-01T00:00:00Z",
    extra: {
      vote: { score: 0, up_count: 0, down_count: 0 },
      is_accepted: false,
    },
    viewer_state: null,
    ...over,
  };
}

/** The `getTopic` envelope — topic fields at top level + nested `posts` page. */
export function topicView(
  t: ForumTopic,
  posts: ForumPost[],
  nextCursor: string | null = null,
): ForumTopicView {
  return {
    ...t,
    posts: page(posts, nextCursor) as ForumTopicView["posts"],
  };
}

/** Flush microtasks + the macrotask the fake fetch resolves on. */
export function flush(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, 0));
}
