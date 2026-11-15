/**
 * In-memory mock backend for the FORUM playground — no network.
 *
 * Mirrors the chat playground's `mock.ts` approach: a real `ForumClient`
 * (`@axiomasoft/chatom-forum`) on an injectable **fake `fetch`** that serves seed data and
 * routes on (method, path) against the real forum REST contract (topics, votes,
 * accept, taxonomy, search, read, subscriptions). Every mutation
 * (`vote`/`accept`/`reply`) updates the in-memory `ForumDb`, so interactions are
 * live in the demo.
 *
 * Poll plumbing: one seeded post carries a `chatom.poll` extension node in its
 * `content`. Because the `@axiomasoft/chatom-poll/vue` `PollRenderer` votes through the CHAT store
 * (`useExtensionAction` → `chat.channel().extensionAction()`), the same poll message
 * is ALSO seeded into a small dedicated `ChatomChat` (a second fake fetch +
 * `FakeTransport`) whose channel/message/instance ids match the forum post — so the
 * inline poll renders its live aggregate and is votable, exactly like the chat
 * playground's PollDemo, without a real backend.
 */

import {
  ChatomChat,
  ChatomClient,
  FakeTransport,
  channelName,
  type Attachment,
  type MessageDocument,
  type CursorPage,
  type FetchLike,
  type Message,
  type MessageExtension,
} from "@axiomasoft/chatom";
import { mockEvent, mockRecovery, type MockEmit } from "./mockWire.js";
import { ForumClient } from "@axiomasoft/chatom-forum";
import type {
  ForumCategory,
  ForumPost,
  ForumSearchResult,
  ForumSubscription,
  ForumTag,
  ForumTopic,
  ForumTopicView,
  ForumVoteProjection,
} from "@axiomasoft/chatom-forum";

/** The acting user (their posts render with the "you" author). */
const ME = "u-me";

/** Author id → display name, for the demo. */
const FORUM_DISPLAY_NAMES: Record<string, string> = {
  [ME]: "You",
  "u-anna": "Anna Schmidt",
  "u-ben": "Ben Carter",
  "u-chloe": "Chloé Martin",
  "u-dmitry": "Dmitry V.",
};

/** The poll instance id carried by the accepted-answer post. */
export const FORUM_POLL_INSTANCE = "forum-poll-1";

/** The single-select poll config seeded inside the accepted answer. */
const FORUM_POLL_CONFIG = {
  question: "Which token strategy should we standardise on?",
  options: [
    { id: "css-vars", label: "CSS custom properties" },
    { id: "sass", label: "Sass maps" },
    { id: "json", label: "JSON design tokens" },
  ],
  allowMultiselect: false,
} as const;

let seq = 0;
function id(prefix: string): string {
  seq += 1;
  return `${prefix}-${Date.now().toString(36)}-${seq.toString(36)}`;
}

function isoMinutesAgo(minutes: number): string {
  return new Date(Date.now() - minutes * 60_000).toISOString();
}

// ---------------------------------------------------------------------------
// Message factory (a forum post is a core Message + forum `extra`/`viewer_state`)
// ---------------------------------------------------------------------------

function emptyPost(
  over: Partial<ForumPost> & Pick<ForumPost, "id" | "channel_id" | "sender">,
): ForumPost {
  return {
    type: "regular",
    status: "sent",
    sender_kind: "human",
    body: "",
    content: null,
    silent: false,
    reply_to_id: null,
    parent_id: null,
    reaction_summary: null,
    client_message_id: null,
    extra_data: null,
    edited_at: null,
    created_at: isoMinutesAgo(0),
    updated_at: "2026-01-01T00:00:00Z",
    extra: {
      vote: { score: 0, up_count: 0, down_count: 0 },
      is_accepted: false,
    },
    viewer_state: null,
    ...over,
  } as ForumPost;
}

// ---------------------------------------------------------------------------
// Rich body demo document (a post with mentions + a link)
// ---------------------------------------------------------------------------

const RICH_POST_DOC: MessageDocument = {
  schemaVersion: 1,
  type: "doc",
  content: [
    {
      type: "paragraph",
      content: [
        { type: "text", text: "Great question. I'd lean on " },
        {
          type: "text",
          text: "CSS custom properties",
          marks: [{ type: "bold" }],
        },
        { type: "text", text: " — see the " },
        {
          type: "link",
          attrs: { href: "https://chatom.dev/docs/theming" },
          content: [{ type: "text", text: "theming guide" }],
        },
        { type: "text", text: ". " },
        {
          type: "mention",
          attrs: { actorType: "user", actorId: "u-anna", label: "@Anna Schmidt" },
        },
        { type: "text", text: " already migrated the palette 🎉" },
      ],
    },
  ],
};

/** The accepted answer's document — carries the interactive `chatom.poll` node. */
const POLL_POST_DOC: MessageDocument = {
  schemaVersion: 1,
  type: "doc",
  content: [
    {
      type: "paragraph",
      content: [
        { type: "text", text: "Here's the decision poll for the team:" },
      ],
    },
    {
      type: "extension",
      attrs: {
        status: "ok",
        reason: null,

        ext: "chatom.poll",
        instanceId: FORUM_POLL_INSTANCE,
        version: 1,
        data: { ...FORUM_POLL_CONFIG },
        fallbackText: "📊 Which token strategy? (CSS vars / Sass / JSON)",
      },
    } as never,
  ],
};

/** The resolved `nodes[]` companion for the poll post (seeded aggregate). */
const POLL_POST_EXTENSIONS: MessageExtension[] = [
  {
    status: "ok",
    reason: null,

    type: "chatom.poll",
    version: 1,
    instanceId: FORUM_POLL_INSTANCE,
    fallbackText: "📊 Which token strategy? (CSS vars / Sass / JSON)",
    data: {
      ...FORUM_POLL_CONFIG,
      tallies: { "css-vars": 5, sass: 1, json: 2 },
      totalVotes: 8,
    },
  },
];

// ---------------------------------------------------------------------------
// Seed shape
// ---------------------------------------------------------------------------

interface PostSeed {
  from: string;
  body: string;
  minutesAgo: number;
  score?: number;
  upCount?: number;
  downCount?: number;
  myVote?: 1 | -1;
  accepted?: boolean;
  content?: MessageDocument;
  nodes?: MessageExtension[];
  attachments?: Attachment[];
}

interface TopicSeed {
  slug: string;
  title: string;
  author: string;
  categorySlug: string | null;
  tagSlugs: string[];
  minutesAgo: number;
  viewCount: number;
  pinned?: boolean;
  /** unread indicator: undefined → read; a number → that many unread. */
  unread?: number;
  posts: PostSeed[];
}

const CATEGORIES: ForumCategory[] = [
  cat("announcements", "Announcements", 0),
  cat("help", "Help & Support", 1),
  cat("show-and-tell", "Show & Tell", 2),
];

function cat(slug: string, title: string, position: number): ForumCategory {
  return {
    id: `cat-${slug}`,
    parent_id: null,
    slug,
    title,
    position,
    config: null,
    created_at: isoMinutesAgo(100_000),
    updated_at: "2026-01-01T00:00:00Z",
  };
}

const TAGS: ForumTag[] = [
  tag("theming", "theming"),
  tag("vue", "vue"),
  tag("performance", "performance"),
  tag("bug", "bug"),
  tag("question", "question"),
];

function tag(slug: string, title: string): ForumTag {
  return {
    id: `tag-${slug}`,
    parent_id: null,
    slug,
    title,
    type: "topic",
    is_restricted: false,
    created_at: isoMinutesAgo(100_000),
    updated_at: "2026-01-01T00:00:00Z",
  };
}

const TOPIC_SEEDS: TopicSeed[] = [
  {
    slug: "which-token-strategy",
    title: "Which token strategy should we standardise on?",
    author: "u-anna",
    categorySlug: "help",
    tagSlugs: ["theming", "question"],
    minutesAgo: 90,
    viewCount: 342,
    pinned: true,
    unread: 3,
    posts: [
      {
        from: "u-anna",
        body: "We keep going back and forth between CSS vars, Sass maps and JSON tokens. What should be the canonical source of truth?",
        minutesAgo: 90,
        score: 12,
        upCount: 12,
        downCount: 0,
      },
      {
        from: "u-ben",
        body: "Great question. I'd lean on CSS custom properties — see the theming guide. @Anna Schmidt already migrated the palette 🎉",
        minutesAgo: 70,
        score: 4,
        upCount: 5,
        downCount: 1,
        myVote: 1,
        content: RICH_POST_DOC,
      },
      {
        from: "u-dmitry",
        body: "Here's the decision poll for the team: (poll renders inline)",
        minutesAgo: 60,
        score: 9,
        upCount: 9,
        downCount: 0,
        accepted: true,
        content: POLL_POST_DOC,
        nodes: POLL_POST_EXTENSIONS,
      },
      {
        from: "u-chloe",
        body: "Voted. CSS vars it is — the runtime theme toggle basically needs them.",
        minutesAgo: 40,
        score: 2,
        upCount: 2,
        downCount: 0,
      },
    ],
  },
  {
    slug: "dark-mode-flicker-on-load",
    title: "Dark mode flickers on first paint",
    author: "u-chloe",
    categorySlug: "help",
    tagSlugs: ["theming", "bug"],
    minutesAgo: 200,
    viewCount: 128,
    unread: 1,
    posts: [
      {
        from: "u-chloe",
        body: "On a hard refresh the app flashes light before switching to dark. Anyone hit this?",
        minutesAgo: 200,
        score: 6,
        upCount: 6,
        downCount: 0,
      },
    ],
  },
  {
    slug: "vue-adapter-tree-shaking",
    title: "Does the Vue adapter tree-shake unused components?",
    author: "u-ben",
    categorySlug: "help",
    tagSlugs: ["vue", "performance", "question"],
    minutesAgo: 520,
    viewCount: 87,
    posts: [
      {
        from: "u-ben",
        body: "If I only import ChannelList, do the widget bits get dropped from my bundle?",
        minutesAgo: 520,
        score: 3,
        upCount: 3,
        downCount: 0,
      },
      {
        from: "u-dmitry",
        body: "Yes — every component is a named export, so unused ones shake out.",
        minutesAgo: 500,
        score: 7,
        upCount: 7,
        downCount: 0,
        accepted: true,
      },
    ],
  },
  {
    slug: "chatom-v04-released",
    title: "chatom v0.4 is out 🎉",
    author: "u-dmitry",
    categorySlug: "announcements",
    tagSlugs: ["vue"],
    minutesAgo: 1_440,
    viewCount: 903,
    pinned: true,
    posts: [
      {
        from: "u-dmitry",
        body: "Cascade-layer theming, the widget shell and the extension registry all landed. Changelog inside.",
        minutesAgo: 1_440,
        score: 21,
        upCount: 22,
        downCount: 1,
      },
    ],
  },
  {
    slug: "share-your-theme",
    title: "Show & tell: post your custom themes",
    author: "u-anna",
    categorySlug: "show-and-tell",
    tagSlugs: ["theming"],
    minutesAgo: 2_880,
    viewCount: 240,
    posts: [
      {
        from: "u-anna",
        body: "Drop a screenshot of your palette. I'll start — a warm slate ramp.",
        minutesAgo: 2_880,
        score: 8,
        upCount: 8,
        downCount: 0,
      },
    ],
  },
  {
    slug: "reactions-not-updating-live",
    title: "Reactions don't update live for other tabs",
    author: "u-chloe",
    categorySlug: "help",
    tagSlugs: ["bug", "vue"],
    minutesAgo: 4_320,
    viewCount: 56,
    posts: [
      {
        from: "u-chloe",
        body: "A reaction added in one tab only shows in the other after a reload. Broadcast issue?",
        minutesAgo: 4_320,
        score: 1,
        upCount: 1,
        downCount: 0,
      },
    ],
  },
];

interface TopicRow {
  topic: ForumTopic;
  posts: ForumPost[];
  /** Category slug for filtering; null = root. */
  categorySlug: string | null;
  /** Tag slugs for filtering. */
  tagSlugs: string[];
  /** Full-text corpus (author bodies), for search. */
  authorOf: Map<string, string>;
}

// ---------------------------------------------------------------------------
// The in-memory forum database
// ---------------------------------------------------------------------------

class ForumDb {
  readonly rows: TopicRow[] = [];
  /** instanceId ↔ the message it lives on (poll plumbing). */
  pollMessageId: string | null = null;
  pollChannelId: string | null = null;

  constructor() {
    for (const seed of TOPIC_SEEDS) {
      const channelId = id("ch");
      const tags = TAGS.filter((t) => seed.tagSlugs.includes(t.slug));
      const posts: ForumPost[] = seed.posts.map((p) =>
        emptyPost({
          id: id("m"),
          channel_id: channelId,
          sender: { type: "user", id: p.from },
          body: p.body,
          created_at: isoMinutesAgo(p.minutesAgo),
          ...(p.content ? { content: p.content } : {}),
          ...(p.nodes ? { nodes: p.nodes } : {}),
          ...(p.attachments ? { attachments: p.attachments } : {}),
          extra: {
            vote: {
              score: p.score ?? 0,
              up_count: p.upCount ?? 0,
              down_count: p.downCount ?? 0,
            },
            is_accepted: p.accepted === true,
          },
          viewer_state: p.myVote ? { vote: { myVote: p.myVote } } : null,
        }),
      );
      const first = posts[0];
      const accepted = posts.find((p) => p.extra?.is_accepted === true);

      // Locate the poll post's ids so the chat mock can mirror them.
      const pollPost = posts.find((p) =>
        p.nodes?.some((e) => e.instanceId === FORUM_POLL_INSTANCE),
      );
      if (pollPost) {
        this.pollMessageId = pollPost.id;
        this.pollChannelId = channelId;
      }

      const authorOf = new Map<string, string>();
      for (const p of posts) {
        authorOf.set(p.id, p.sender.id);
      }

      const topic: ForumTopic = {
        channel_id: channelId,
        slug: seed.slug,
        first_message_id: first?.id ?? null,
        accepted_message_id: accepted?.id ?? null,
        accepted_at: accepted ? isoMinutesAgo(30) : null,
        accepted_by: accepted ? { type: "user", id: seed.author } : null,
        hot_rank_key: "0",
        top_rank_key: "0",
        ranking_mode: "live",
        forum_mode: "qa",
        sort_mode: "hot",
        view_count: seed.viewCount,
        pinned_at: seed.pinned ? isoMinutesAgo(seed.minutesAgo) : null,
        closed_at: null,
        category_id: seed.categorySlug ? `cat-${seed.categorySlug}` : null,
        hot_score: 1_000 - seed.minutesAgo,
        top_score: first?.extra?.vote.score ?? 0,
        needs_rerank: false,
        score_updated_at: isoMinutesAgo(5),
        seo_meta: { title: seed.title },
        tags,
        created_at: isoMinutesAgo(seed.minutesAgo),
        updated_at: "2026-01-01T00:00:00Z",
        viewer_state:
          seed.unread && seed.unread > 0
            ? {
                read: {
                  status: "unread",
                  last_seen_post_number: 0,
                  latest_post_number: posts.length,
                  unread_count: seed.unread,
                },
              }
            : null,
      };

      this.rows.push({
        topic,
        posts,
        categorySlug: seed.categorySlug,
        tagSlugs: seed.tagSlugs,
        authorOf,
      });
    }
  }

  rowBySlug(slug: string): TopicRow | undefined {
    return this.rows.find((r) => r.topic.slug === slug);
  }

  findPost(messageId: string): { row: TopicRow; post: ForumPost } | undefined {
    for (const row of this.rows) {
      const post = row.posts.find((p) => p.id === messageId);
      if (post) {
        return { row, post };
      }
    }
    return undefined;
  }

  /** Sort the topic list for a feed order. */
  sorted(sort: string | undefined): ForumTopic[] {
    const list = this.rows.map((r) => r.topic);
    const byPinnedThen = (key: (t: ForumTopic) => number): ForumTopic[] =>
      [...list].sort((a, b) => {
        const pinDelta = Number(!!b.pinned_at) - Number(!!a.pinned_at);
        if (pinDelta !== 0) {
          return pinDelta;
        }
        return key(b) - key(a);
      });

    switch (sort) {
      case "top":
        return byPinnedThen((t) => t.top_score ?? 0);
      case "latest":
      case "new":
        return byPinnedThen((t) => Date.parse(t.created_at ?? "") || 0);
      case "hot":
      default:
        return byPinnedThen((t) => t.hot_score ?? 0);
    }
  }

  /**
   * Cast the acting viewer's vote on a post: records `myVote` and recomputes the
   * shared aggregate by the delta of the viewer's own ballot. Returns the reconciled
   * projection the `vote` endpoint responds with.
   */
  castVote(
    messageId: string,
    value: 1 | -1 | 0,
  ): ForumVoteProjection | undefined {
    const found = this.findPost(messageId);
    if (!found) {
      return undefined;
    }
    const { post } = found;
    const agg = post.extra?.vote ?? { score: 0, up_count: 0, down_count: 0 };
    const was = post.viewer_state?.vote?.myVote ?? 0;

    const wasUp = was === 1 ? 1 : 0;
    const wasDown = was === -1 ? 1 : 0;
    const isUp = value === 1 ? 1 : 0;
    const isDown = value === -1 ? 1 : 0;

    const up_count = Math.max(0, agg.up_count + (isUp - wasUp));
    const down_count = Math.max(0, agg.down_count + (isDown - wasDown));
    const score = up_count - down_count;

    post.extra = {
      vote: { score, up_count, down_count },
      is_accepted: post.extra?.is_accepted ?? false,
    };
    post.viewer_state =
      value === 0
        ? null
        : { ...(post.viewer_state ?? {}), vote: { myVote: value } };

    return { myVote: value, score, up_count, down_count };
  }

  /** Mark a post accepted (and clear every other post in its topic). */
  accept(slug: string, messageId: string): ForumTopic | undefined {
    const row = this.rowBySlug(slug);
    if (!row) {
      return undefined;
    }
    for (const post of row.posts) {
      post.extra = {
        vote: post.extra?.vote ?? { score: 0, up_count: 0, down_count: 0 },
        is_accepted: post.id === messageId,
      };
    }
    row.topic = {
      ...row.topic,
      accepted_message_id: messageId,
      accepted_at: isoMinutesAgo(0),
    };
    return row.topic;
  }

  /** Append a reply post to a topic's channel and return it. */
  reply(channelId: string, body: string): ForumPost | undefined {
    const row = this.rows.find((r) => r.topic.channel_id === channelId);
    if (!row) {
      return undefined;
    }
    const post = emptyPost({
      id: id("m"),
      channel_id: channelId,
      sender: { type: "user", id: ME },
      body,
      created_at: new Date().toISOString(),
    });
    row.posts.push(post);
    row.authorOf.set(post.id, ME);
    row.topic = { ...row.topic, updated_at: post.created_at };
    return post;
  }

  /** Create a new topic (root of a new channel) and return it. */
  createTopic(
    title: string,
    body: string,
    categorySlug: string | undefined,
    tagSlugs: string[],
  ): ForumTopic {
    const channelId = id("ch");
    const slug = slugify(title);
    const post = emptyPost({
      id: id("m"),
      channel_id: channelId,
      sender: { type: "user", id: ME },
      body,
      created_at: new Date().toISOString(),
    });
    const tags = TAGS.filter((t) => tagSlugs.includes(t.slug));
    const topic: ForumTopic = {
      channel_id: channelId,
      slug,
      first_message_id: post.id,
      accepted_message_id: null,
      accepted_at: null,
      accepted_by: null,
      hot_rank_key: "0",
      top_rank_key: "0",
      ranking_mode: "live",
      forum_mode: "qa",
      sort_mode: "hot",
      view_count: 0,
      pinned_at: null,
      closed_at: null,
      category_id: categorySlug ? `cat-${categorySlug}` : null,
      hot_score: 1_000,
      top_score: 0,
      needs_rerank: false,
      score_updated_at: new Date().toISOString(),
      seo_meta: { title },
      tags,
      created_at: post.created_at,
      updated_at: "2026-01-01T00:00:00Z",
      viewer_state: null,
    };
    this.rows.unshift({
      topic,
      posts: [post],
      categorySlug: categorySlug ?? null,
      tagSlugs,
      authorOf: new Map([[post.id, ME]]),
    });
    return topic;
  }

  /** Run a plain-text search over post bodies + facets. */
  search(options: {
    q?: string;
    category?: string;
    tag?: string;
    author?: string;
    solved?: boolean;
  }): ForumSearchResult[] {
    const q = (options.q ?? "").trim().toLowerCase();
    const hits: ForumSearchResult[] = [];
    for (const row of this.rows) {
      if (options.category && row.categorySlug !== options.category) {
        continue;
      }
      if (options.tag && !row.tagSlugs.includes(options.tag)) {
        continue;
      }
      const solved = row.topic.accepted_message_id != null;
      if (options.solved !== undefined && options.solved !== solved) {
        continue;
      }
      const title =
        !Array.isArray(row.topic.seo_meta) &&
        typeof row.topic.seo_meta?.title === "string"
          ? row.topic.seo_meta.title
          : "";
      for (const post of row.posts) {
        if (options.author && post.sender.id !== options.author) {
          continue;
        }
        const text = post.body ?? "";
        // Match the query against the post body OR the topic title (so a hit on the
        // title still surfaces via its first post).
        const haystack = `${text}\n${title}`.toLowerCase();
        if (q.length > 0 && !haystack.includes(q)) {
          continue;
        }
        hits.push({
          message_id: post.id,
          channel_id: post.channel_id,
          category_id: row.topic.category_id,
          author: post.sender,
          is_accepted: post.extra?.is_accepted === true,
          snippet: snippet(text, q),
          created_at: post.created_at,
        });
      }
    }
    return hits;
  }
}

function slugify(title: string): string {
  return (
    title
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, "-")
      .replace(/^-+|-+$/g, "")
      .slice(0, 60) || `topic-${seq}`
  );
}

function snippet(text: string, q: string): string {
  if (q.length === 0) {
    return text.slice(0, 140);
  }
  const at = text.toLowerCase().indexOf(q);
  if (at < 0) {
    return text.slice(0, 140);
  }
  const start = Math.max(0, at - 30);
  return (start > 0 ? "…" : "") + text.slice(start, start + 140);
}

// ---------------------------------------------------------------------------
// HTTP plumbing
// ---------------------------------------------------------------------------

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

function cursorPage<T>(data: T[]): CursorPage<T> {
  return {
    data,
    links: { first: null, last: null, prev: null, next: null },
    meta: { path: "", per_page: 50, next_cursor: null, prev_cursor: null },
  };
}

function parseBody(init: RequestInit | undefined): Record<string, unknown> {
  if (!init?.body || typeof init.body !== "string") {
    return {};
  }
  try {
    return JSON.parse(init.body) as Record<string, unknown>;
  } catch {
    return {};
  }
}

/** A live subscription record (in-memory), keyed by (target_type, target_id). */
const subscriptions = new Map<string, ForumSubscription>();

/**
 * Build the fake forum fetch over the db. Routes every endpoint the forum composables
 * exercise; anything else returns an empty 204 so the demo never crashes.
 */
function makeForumFetch(db: ForumDb): FetchLike {
  return async (rawUrl, init) => {
    const method = (init?.method ?? "GET").toUpperCase();
    const url = new URL(rawUrl);
    const path = url.pathname.replace(/^.*\/api\/v1\/chatom/, "");
    const qp = url.searchParams;

    // GET /forum/topics
    if (method === "GET" && path === "/forum/topics") {
      let topics = db.sorted(qp.get("sort") ?? undefined);
      const category = qp.get("category");
      const tagSlug = qp.get("tag");
      if (category) {
        topics = topics.filter(
          (t) => db.rowBySlug(t.slug)?.categorySlug === category,
        );
      }
      if (tagSlug) {
        topics = topics.filter((t) =>
          db.rowBySlug(t.slug)?.tagSlugs.includes(tagSlug),
        );
      }
      return jsonResponse(cursorPage(topics));
    }

    // POST /forum/topics
    if (method === "POST" && path === "/forum/topics") {
      const body = parseBody(init);
      const topic = db.createTopic(
        typeof body.title === "string" ? body.title : "Untitled",
        typeof body.body === "string" ? body.body : "",
        typeof body.category === "string" ? body.category : undefined,
        Array.isArray(body.tags)
          ? (body.tags as unknown[]).filter(
              (t): t is string => typeof t === "string",
            )
          : [],
      );
      return jsonResponse(topic, 201);
    }

    // GET /forum/topics/{slug}
    const topicGet = path.match(/^\/forum\/topics\/([^/]+)$/);
    if (method === "GET" && topicGet) {
      const row = db.rowBySlug(decodeURIComponent(topicGet[1]!));
      if (!row) {
        return new Response(null, { status: 404 });
      }
      const view: ForumTopicView = {
        ...row.topic,
        posts: cursorPage(row.posts),
      };
      return jsonResponse(view);
    }

    // POST /forum/topics/{slug}/accept
    const acceptMatch = path.match(/^\/forum\/topics\/([^/]+)\/accept$/);
    if (method === "POST" && acceptMatch) {
      const slug = decodeURIComponent(acceptMatch[1]!);
      const body = parseBody(init);
      const messageId =
        typeof body.message_id === "string" ? body.message_id : "";
      const topic = db.accept(slug, messageId);
      return topic ? jsonResponse(topic) : new Response(null, { status: 404 });
    }

    // POST /forum/topics/{slug}/read
    const readMatch = path.match(/^\/forum\/topics\/([^/]+)\/read$/);
    if (method === "POST" && readMatch) {
      const slug = decodeURIComponent(readMatch[1]!);
      const row = db.rowBySlug(slug);
      if (row) {
        row.topic = { ...row.topic, viewer_state: null };
      }
      return jsonResponse({
        channel_id: row?.topic.channel_id ?? "",
        member: { type: "user", id: ME },
        last_seen_post_number: row?.posts.length ?? 0,
        last_read_at: new Date().toISOString(),
        notification_level: "normal",
      });
    }

    // POST /forum/messages/{id}/vote
    const voteMatch = path.match(/^\/forum\/messages\/([^/]+)\/vote$/);
    if (method === "POST" && voteMatch) {
      const messageId = decodeURIComponent(voteMatch[1]!);
      const body = parseBody(init);
      const value = (body.value === 1 || body.value === -1 ? body.value : 0) as
        1 | -1 | 0;
      const vote = db.castVote(messageId, value);
      return vote
        ? jsonResponse({ vote })
        : new Response(null, { status: 404 });
    }

    // POST /channels/{id}/messages  (a reply is a CORE message send)
    const reply = path.match(/^\/channels\/([^/]+)\/messages$/);
    if (method === "POST" && reply) {
      const channelId = decodeURIComponent(reply[1]!);
      const body = parseBody(init);
      const post = db.reply(
        channelId,
        typeof body.body === "string" ? body.body : "",
      );
      return post
        ? jsonResponse(post, 201)
        : new Response(null, { status: 404 });
    }

    // GET /forum/categories
    if (method === "GET" && path === "/forum/categories") {
      return jsonResponse({ data: CATEGORIES });
    }

    // GET /forum/tags
    if (method === "GET" && path === "/forum/tags") {
      return jsonResponse({ data: TAGS });
    }

    // GET /forum/search
    if (method === "GET" && path === "/forum/search") {
      const q = qp.get("q");
      const category = qp.get("category");
      const tagSlug = qp.get("tag");
      const author = qp.get("author");
      const solved = qp.get("solved");
      const results = db.search({
        ...(q !== null ? { q } : {}),
        ...(category !== null ? { category } : {}),
        ...(tagSlug !== null ? { tag: tagSlug } : {}),
        ...(author !== null ? { author } : {}),
        ...(solved !== null ? { solved: solved === "true" } : {}),
      });
      return jsonResponse(cursorPage(results));
    }

    // GET /forum/subscriptions
    if (method === "GET" && path === "/forum/subscriptions") {
      return jsonResponse({ data: [...subscriptions.values()] });
    }

    // POST / PUT /forum/subscriptions
    if (
      (method === "POST" || method === "PUT") &&
      path === "/forum/subscriptions"
    ) {
      const body = parseBody(init);
      const sub: ForumSubscription = {
        id: id("sub"),
        member: { type: "user", id: ME },
        target_type:
          (body.target_type as ForumSubscription["target_type"]) ?? "topic",
        target_id: typeof body.target_id === "string" ? body.target_id : "",
        level: (body.level as ForumSubscription["level"]) ?? "normal",
        created_at: new Date().toISOString(),
        updated_at: "2026-01-01T00:00:00Z",
      };
      subscriptions.set(`${sub.target_type}:${sub.target_id}`, sub);
      return jsonResponse(sub, method === "POST" ? 201 : 200);
    }

    // DELETE /forum/subscriptions
    if (method === "DELETE" && path === "/forum/subscriptions") {
      const body = parseBody(init);
      subscriptions.delete(
        `${String(body.target_type)}:${String(body.target_id)}`,
      );
      return new Response(null, { status: 204 });
    }

    return new Response(null, { status: 204 });
  };
}

// ---------------------------------------------------------------------------
// Public handle
// ---------------------------------------------------------------------------

export interface MockForum {
  /** The real ForumClient the components consume via <ForumProvider>. */
  client: ForumClient;
  /** A dedicated chat client whose store carries the poll message (poll plumbing). */
  chat: ChatomChat;
  db: ForumDb;
  /** The channel/message/instance ids of the inline poll post (for the poll demo). */
  pollTarget():
    { channelId: string; messageId: string; instanceId: string } | undefined;
}

/**
 * Build the whole forum mock: a `ForumClient` on the fake forum fetch, plus a small
 * dedicated `ChatomChat` that seeds the poll message so the inline `chatom.poll`
 * renders its live aggregate and votes (its own fake fetch handles the poll's
 * `vote` action endpoint + the read/history load, mirroring the chat playground).
 */
export function createMockForum(): MockForum {
  const db = new ForumDb();

  const client = new ForumClient({
    baseUrl: "https://forum.playground.local/api/v1/chatom",
    fetch: makeForumFetch(db),
  });

  // --- poll plumbing: a dedicated chat store for the poll message --------------
  const pollChannelId = db.pollChannelId ?? "";
  const pollMessageId = db.pollMessageId ?? "";
  const pollExtensions: MessageExtension[] = POLL_POST_EXTENSIONS.map((e) => ({
    ...e,
    data: { ...e.data },
  }));

  const chatTransport = new FakeTransport();
  const chatEmit: MockEmit = (channelId, event, payload, actor) => {
    const envelope = mockEvent(channelId, event, payload, actor);
    chatTransport.emit(channelName(channelId), event, envelope);
    return envelope.id;
  };

  const pollMessage: Message = {
    position: 0,
    revision: 1,
    viewer_state: null,

    id: pollMessageId,
    channel_id: pollChannelId,
    sender: { type: "user", id: "u-dmitry" },
    sender_kind: "human",
    type: "regular",
    status: "sent",
    body: "Which token strategy should we standardise on?",
    content: POLL_POST_DOC,
    nodes: pollExtensions,
    silent: false,
    reply_to_id: null,
    parent_id: null,
    reaction_summary: null,
    client_message_id: null,
    extra_data: null,
    edited_at: null,
    created_at: isoMinutesAgo(60),
    updated_at: "2026-01-01T00:00:00Z",
    extra: null,
  };

  const chatClient = new ChatomClient({
    baseUrl: "https://forum-chat.playground.local/api/v1/chatom",
    fetch: makeChatPollFetch(
      pollChannelId,
      pollMessage,
      pollExtensions,
      chatEmit,
    ),
  });
  const chat = new ChatomChat({
    client: chatClient,
    transport: chatTransport,
    userId: ME,
    generateId: () => id("cmid"),
  });
  chat.connect();

  function pollTarget():
    { channelId: string; messageId: string; instanceId: string } | undefined {
    if (!pollChannelId || !pollMessageId) {
      return undefined;
    }
    return {
      channelId: pollChannelId,
      messageId: pollMessageId,
      instanceId: FORUM_POLL_INSTANCE,
    };
  }

  return { client, chat, db, pollTarget };
}

/**
 * The poll message's chat fetch: serves the single poll message on history load and
 * handles the `vote` action endpoint by recomputing the aggregate + echoing an
 * actor-tagged `extension.updated`. Mirrors the chat playground's action route.
 */
function makeChatPollFetch(
  channelId: string,
  message: Message,
  nodes: MessageExtension[],
  emit: MockEmit,
): FetchLike {
  /** per-actor vote record for the poll (recompute tallies). */
  const votes = new Map<string, string[]>();

  return async (rawUrl, init) => {
    const method = (init?.method ?? "GET").toUpperCase();
    const url = new URL(rawUrl);
    const path = url.pathname.replace(/^.*\/api\/v1\/chatom/, "");

    const recovery = path.match(/^\/channels\/([^/]+)\/recovery$/);
    if (method === "GET" && recovery && decodeURIComponent(recovery[1]!) === channelId) {
      return jsonResponse(mockRecovery({
        id: channelId,
        revision: 1,
        type: "group",
        name: "Forum poll",
        title: null,
        locked_at: null,
        frozen: false,
        member_count: 1,
        settings: null,
        extra_data: null,
        last_message_at: message.created_at,
        archived_at: null,
        created_at: message.created_at ?? isoMinutesAgo(60),
        updated_at: message.updated_at ?? isoMinutesAgo(0),
      }, [], [message]));
    }

    // GET /channels/{id}/messages → the single poll message
    const msgList = path.match(/^\/channels\/([^/]+)\/messages$/);
    if (method === "GET" && msgList) {
      const forChannel = decodeURIComponent(msgList[1]!) === channelId;
      return jsonResponse(cursorPage(forChannel ? [message] : []));
    }

    // POST /messages/{id}/nodes/{instance}/actions → vote
    const action = path.match(/^\/messages\/([^/]+)\/nodes\/([^/]+)\/actions$/);
    if (method === "POST" && action) {
      const instanceId = decodeURIComponent(action[2]!);
      const body = parseBody(init);
      const idempotencyKey =
        typeof body.idempotency_key === "string" ? body.idempotency_key : null;
      const selection = Array.isArray(body.value)
        ? (body.value as unknown[]).filter(
            (v): v is string => typeof v === "string",
          )
        : typeof body.value === "string"
          ? [body.value]
          : [];
      votes.set(ME, selection);

      const entry = nodes.find((e) => e.instanceId === instanceId);
      if (!entry) {
        return new Response(null, { status: 404 });
      }
      const optionIds: string[] = FORUM_POLL_CONFIG.options.map((o) => o.id);
      const seededBase: Record<string, number> = {
        "css-vars": 5,
        sass: 1,
        json: 2,
      };
      const tallies: Record<string, number> = { ...seededBase };
      // Remove this actor's previously-seeded ballot? Keep it simple: seed + live.
      let totalVotes = Object.values(seededBase).reduce((a, b) => a + b, 0);
      for (const choices of votes.values()) {
        for (const optionId of choices) {
          if (optionIds.includes(optionId)) {
            tallies[optionId] = (tallies[optionId] ?? 0) + 1;
            totalVotes += 1;
          }
        }
      }
      entry.data = { ...entry.data, tallies, totalVotes };
      entry.version += 1;

      const eventId = emit(channelId, "chatom.extension.updated", {
        message_id: message.id,
        channel_id: channelId,
        instance_id: instanceId,
        type: "chatom.poll",
        version: entry.version,
        data: { tallies, totalVotes },
        actor: { type: "user", id: ME },
        idempotency_key: idempotencyKey,
      });

      return jsonResponse({
        data: { instanceId, tallies, totalVotes, voted: votes.get(ME) ?? [] },
        event_id: eventId,
      });
    }

    // read / everything else → no-op
    return new Response(null, { status: 204 });
  };
}
