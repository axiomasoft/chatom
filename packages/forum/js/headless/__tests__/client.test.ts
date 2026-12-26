import { describe, expect, it } from "vitest";

import {
  ChatomApiError,
  ForumClient,
  createForumClient,
  DEFAULT_FORUM_SPACE,
} from "../index.js";
import { makeFetch } from "./helpers.js";

const BASE = "https://app.test/api/v1/chatom";

function client(
  responses: Parameters<typeof makeFetch>[0],
  options?: Partial<ConstructorParameters<typeof ForumClient>[0]>,
) {
  const fake = makeFetch(responses);
  const forum = new ForumClient({
    baseUrl: BASE,
    fetch: fake.fetch,
    auth: { Authorization: "Bearer t0ken", "X-Chatom-Actor": "42" },
    ...options,
  });
  return { forum, fake };
}

/** A minimal cursor page envelope with a given `data` payload and next cursor. */
function page(data: unknown[], nextCursor: string | null = null) {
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

describe("auth headers (reused @axiomasoft/chatom transport)", () => {
  it("sends injected auth headers + Accept on every request", async () => {
    const { forum, fake } = client([{ json: page([]) }]);

    await forum.listTopics();

    const req = fake.last();
    expect(req.headers.Authorization).toBe("Bearer t0ken");
    expect(req.headers["X-Chatom-Actor"]).toBe("42");
    expect(req.headers.Accept).toBe("application/json");
  });
});

describe("listTopics", () => {
  it("GETs /forum/topics with sort/category/tag/cursor and returns a CursorPage", async () => {
    const topic = { channel_id: "01C", slug: "hello", forum_mode: "flat" };
    const { forum, fake } = client([{ json: page([topic], "NEXT") }]);

    const result = await forum.listTopics({
      sort: "hot",
      category: "help",
      tag: "bug",
      cursor: "abc",
      limit: 10,
    });

    const req = fake.last();
    expect(req.method).toBe("GET");
    const url = new URL(req.url);
    expect(url.pathname).toBe("/api/v1/chatom/forum/topics");
    expect(url.searchParams.get("sort")).toBe("hot");
    expect(url.searchParams.get("category")).toBe("help");
    expect(url.searchParams.get("tag")).toBe("bug");
    expect(url.searchParams.get("cursor")).toBe("abc");
    expect(url.searchParams.get("limit")).toBe("10");
    expect(result.meta.next_cursor).toBe("NEXT");
    expect(result.data[0]?.slug).toBe("hello");
  });

  it("omits undefined query params (first page, no filters)", async () => {
    const { forum, fake } = client([{ json: page([]) }]);

    await forum.listTopics();

    expect(fake.last().url).toBe(`${BASE}/forum/topics`);
    expect(fake.last().url).not.toContain("sort");
    expect(fake.last().url).not.toContain("cursor");
  });
});

describe("createTopic", () => {
  it("POSTs /forum/topics with the JSON body and returns the topic", async () => {
    const created = { channel_id: "01C", slug: "how-to", forum_mode: "flat" };
    const { forum, fake } = client([{ status: 201, json: created }]);

    const result = await forum.createTopic({
      title: "How to?",
      body: "Question body",
      forum_mode: "flat",
      category: "help",
      tags: ["bug", "urgent"],
    });

    const req = fake.last();
    expect(req.method).toBe("POST");
    expect(req.url).toBe(`${BASE}/forum/topics`);
    expect(req.headers["Content-Type"]).toBe("application/json");
    expect(req.body).toEqual({
      title: "How to?",
      body: "Question body",
      forum_mode: "flat",
      category: "help",
      tags: ["bug", "urgent"],
    });
    expect(result).toEqual(created);
  });

  it("accepts a structured message-document as the first post", async () => {
    const { forum, fake } = client([{ status: 201, json: { slug: "x" } }]);
    const content = { schemaVersion: 1, type: "doc", content: [] };

    await forum.createTopic({ title: "T", content });

    expect((fake.last().body as { content: unknown }).content).toEqual(content);
  });
});

describe("getTopic", () => {
  it("GETs /forum/topics/{slug} and exposes the nested posts cursor", async () => {
    const view = {
      channel_id: "01C",
      slug: "hello",
      forum_mode: "flat",
      posts: page([{ id: "01M", channel_id: "01C", body: "First" }], "PNEXT"),
    };
    const { posts, ...topic } = view;
    const { forum, fake } = client([{ json: { data: topic, posts } }]);

    const result = await forum.getTopic("hello", { cursor: "c1", limit: 25 });

    const req = fake.last();
    expect(req.method).toBe("GET");
    const url = new URL(req.url);
    expect(url.pathname).toBe("/api/v1/chatom/forum/topics/hello");
    expect(url.searchParams.get("cursor")).toBe("c1");
    expect(url.searchParams.get("limit")).toBe("25");
    expect(result.slug).toBe("hello");
    expect(result.posts.meta.next_cursor).toBe("PNEXT");
    expect(result.posts.data[0]?.id).toBe("01M");
  });

  it("URL-encodes a slug path segment", async () => {
    const { forum, fake } = client([
      { json: { slug: "a b", posts: page([]) } },
    ]);
    await forum.getTopic("a b");
    expect(new URL(fake.last().url).pathname).toBe(
      "/api/v1/chatom/forum/topics/a%20b",
    );
  });
});

describe("reply (core message send with the forum space)", () => {
  it("POSTs /channels/{id}/messages threading the default forum space", async () => {
    const message = { id: "01M", channel_id: "01C", body: "A reply" };
    const { forum, fake } = client([{ status: 201, json: message }]);

    const result = await forum.reply("01C", {
      body: "A reply",
      client_message_id: "c-1",
    });

    const req = fake.last();
    expect(req.method).toBe("POST");
    const url = new URL(req.url);
    expect(url.pathname).toBe("/api/v1/chatom/channels/01C/messages");
    expect(url.searchParams.get("space")).toBe(DEFAULT_FORUM_SPACE);
    expect(req.body).toEqual({ body: "A reply", client_message_id: "c-1" });
    expect(result).toEqual(message);
  });

  it("honours a custom forum space from client options", async () => {
    const { forum, fake } = client([{ status: 201, json: { id: "01M" } }], {
      space: "community",
    });

    await forum.reply("01C", { body: "hi" });

    expect(new URL(fake.last().url).searchParams.get("space")).toBe(
      "community",
    );
  });
});

describe("accept", () => {
  it("POSTs /forum/topics/{slug}/accept with message_id", async () => {
    const topic = { slug: "hello", accepted_message_id: "01M" };
    const { forum, fake } = client([{ json: { data: topic } }]);

    const result = await forum.accept("hello", "01M");

    const req = fake.last();
    expect(req.method).toBe("POST");
    expect(req.url).toBe(`${BASE}/forum/topics/hello/accept`);
    expect(req.body).toEqual({ message_id: "01M" });
    expect(result.accepted_message_id).toBe("01M");
  });
});

describe("vote", () => {
  it("POSTs the value and unwraps the { vote } projection", async () => {
    const projection = { myVote: 1, score: 5, up_count: 6, down_count: 1 };
    const { forum, fake } = client([{ json: { vote: projection } }]);

    const result = await forum.vote("01M", 1);

    const req = fake.last();
    expect(req.method).toBe("POST");
    expect(req.url).toBe(`${BASE}/forum/messages/01M/vote`);
    expect(req.body).toEqual({ value: 1 });
    expect(result).toEqual(projection);
    expect(result.myVote).toBe(1);
  });

  it("sends value 0 to clear a vote", async () => {
    const { forum, fake } = client([
      { json: { vote: { myVote: 0, score: 4, up_count: 5, down_count: 1 } } },
    ]);

    const result = await forum.vote("01M", 0);

    expect(fake.last().body).toEqual({ value: 0 });
    expect(result.myVote).toBe(0);
  });
});

describe("flag", () => {
  it("POSTs /forum/messages/{id}/flag with reason and returns the flag", async () => {
    const flag = { id: "01F", message_id: "01M", reason: "spam" };
    const { forum, fake } = client([{ status: 201, json: { data: flag } }]);

    const result = await forum.flag("01M", "spam");

    const req = fake.last();
    expect(req.method).toBe("POST");
    expect(req.url).toBe(`${BASE}/forum/messages/01M/flag`);
    expect(req.body).toEqual({ reason: "spam" });
    expect(result).toEqual(flag);
  });
});

describe("hide / restore", () => {
  it("hide POSTs reason_code + note and returns the post", async () => {
    const post = { id: "01M", status: "sent" };
    const { forum, fake } = client([{ json: { data: post } }]);

    const result = await forum.hide("01M", {
      revision: 3,
      reason_code: "abuse",
      note: "off-topic",
    });

    const req = fake.last();
    expect(req.method).toBe("POST");
    expect(req.url).toBe(`${BASE}/forum/messages/01M/hide`);
    expect(req.body).toEqual({
      revision: 3,
      reason_code: "abuse",
      note: "off-topic",
    });
    expect(result.id).toBe("01M");
  });

  it("hide with no reason POSTs the required revision", async () => {
    const { forum, fake } = client([{ json: { id: "01M" } }]);
    await forum.hide("01M", { revision: 3 });
    expect(fake.last().body).toEqual({ revision: 3 });
  });

  it("restore POSTs /forum/messages/{id}/restore with a revision", async () => {
    const { forum, fake } = client([{ json: { id: "01M" } }]);

    const result = await forum.restore("01M", { revision: 4 });

    const req = fake.last();
    expect(req.method).toBe("POST");
    expect(req.url).toBe(`${BASE}/forum/messages/01M/restore`);
    expect(req.body).toEqual({ revision: 4 });
    expect(result.id).toBe("01M");
  });
});

describe("listFlags", () => {
  it("GETs /forum/topics/{slug}/flags cursor-paginated", async () => {
    const { forum, fake } = client([
      { json: page([{ id: "01F", message_id: "01M" }], "FNEXT") },
    ]);

    const result = await forum.listFlags("hello", { cursor: "c", limit: 30 });

    const req = fake.last();
    expect(req.method).toBe("GET");
    const url = new URL(req.url);
    expect(url.pathname).toBe("/api/v1/chatom/forum/topics/hello/flags");
    expect(url.searchParams.get("cursor")).toBe("c");
    expect(url.searchParams.get("limit")).toBe("30");
    expect(result.meta.next_cursor).toBe("FNEXT");
    expect(result.data[0]?.id).toBe("01F");
  });
});

describe("resolveFlag", () => {
  it("POSTs /forum/flags/{id}/resolve and resolves void on 204", async () => {
    const { forum, fake } = client([{ status: 204 }]);

    await expect(forum.resolveFlag("01F")).resolves.toBeUndefined();

    const req = fake.last();
    expect(req.method).toBe("POST");
    expect(req.url).toBe(`${BASE}/forum/flags/01F/resolve`);
  });
});

describe("markRead", () => {
  it("POSTs post_number and parses the read state", async () => {
    const state = {
      channel_id: "01C",
      member_id: "42",
      last_seen_post_number: 7,
      last_read_at: null,
      notification_level: "tracking",
    };
    const { forum, fake } = client([{ json: { data: state } }]);

    const result = await forum.markRead("hello", { post_number: 7 });

    const req = fake.last();
    expect(req.method).toBe("POST");
    expect(req.url).toBe(`${BASE}/forum/topics/hello/read`);
    expect(req.body).toEqual({ post_number: 7 });
    expect(result.last_seen_post_number).toBe(7);
  });

  it("POSTs message_id when given instead", async () => {
    const { forum, fake } = client([
      { json: { channel_id: "01C", last_seen_post_number: 3 } },
    ]);

    await forum.markRead("hello", { message_id: "01M" });

    expect(fake.last().body).toEqual({ message_id: "01M" });
  });
});

describe("subscriptions", () => {
  it("listSubscriptions GETs /forum/subscriptions and unwraps { data }", async () => {
    const subs = [
      { id: "01S", member_id: "42", target_type: "topic", target_id: "01C" },
    ];
    const { forum, fake } = client([{ json: { data: subs } }]);

    const result = await forum.listSubscriptions();

    const req = fake.last();
    expect(req.method).toBe("GET");
    expect(req.url).toBe(`${BASE}/forum/subscriptions`);
    expect(result).toEqual(subs);
    expect(result[0]?.target_type).toBe("topic");
  });

  it("createSubscription POSTs the target + level (201)", async () => {
    const sub = {
      id: "01S",
      target_type: "topic",
      target_id: "01C",
      level: "watching",
    };
    const { forum, fake } = client([{ status: 201, json: { data: sub } }]);

    const result = await forum.createSubscription({
      target_type: "topic",
      target_id: "01C",
      level: "watching",
    });

    const req = fake.last();
    expect(req.method).toBe("POST");
    expect(req.url).toBe(`${BASE}/forum/subscriptions`);
    expect(req.body).toEqual({
      target_type: "topic",
      target_id: "01C",
      level: "watching",
    });
    expect(result.level).toBe("watching");
  });

  it("updateSubscription PUTs to switch the level (200)", async () => {
    const { forum, fake } = client([{ json: { id: "01S", level: "muted" } }]);

    const result = await forum.updateSubscription({
      target_type: "category",
      target_id: "01K",
      level: "muted",
    });

    const req = fake.last();
    expect(req.method).toBe("PUT");
    expect(req.url).toBe(`${BASE}/forum/subscriptions`);
    expect(req.body).toEqual({
      target_type: "category",
      target_id: "01K",
      level: "muted",
    });
    expect(result.level).toBe("muted");
  });

  it("deleteSubscription DELETEs with the target body and resolves on 204", async () => {
    const { forum, fake } = client([{ status: 204 }]);

    await expect(
      forum.deleteSubscription({ target_type: "tag", target_id: "01T" }),
    ).resolves.toBeUndefined();

    const req = fake.last();
    expect(req.method).toBe("DELETE");
    expect(req.url).toBe(`${BASE}/forum/subscriptions`);
    expect(req.body).toEqual({ target_type: "tag", target_id: "01T" });
  });
});

describe("taxonomy", () => {
  it("listCategories GETs /forum/categories and unwraps { data }", async () => {
    const cats = [{ id: "01K", slug: "help", title: "Help", position: 0 }];
    const { forum, fake } = client([{ json: { data: cats } }]);

    const result = await forum.listCategories();

    expect(fake.last().method).toBe("GET");
    expect(fake.last().url).toBe(`${BASE}/forum/categories`);
    expect(result).toEqual(cats);
  });

  it("listTags GETs /forum/tags and unwraps { data }", async () => {
    const tags = [
      { id: "01T", slug: "bug", title: "Bug", is_restricted: false },
    ];
    const { forum, fake } = client([{ json: { data: tags } }]);

    const result = await forum.listTags();

    expect(fake.last().url).toBe(`${BASE}/forum/tags`);
    expect(result[0]?.slug).toBe("bug");
  });
});

describe("search", () => {
  it("GETs /forum/search with q + facets and returns a CursorPage", async () => {
    const hit = {
      message_id: "01M",
      channel_id: "01C",
      author_id: "9",
      is_accepted: true,
      snippet: "match…",
    };
    const { forum, fake } = client([{ json: page([hit], "SNEXT") }]);

    const result = await forum.search({
      q: "needle",
      category: "help",
      tag: "bug",
      author: "9",
      solved: true,
      sort: "relevance",
      cursor: "c",
      limit: 15,
    });

    const req = fake.last();
    expect(req.method).toBe("GET");
    const url = new URL(req.url);
    expect(url.pathname).toBe("/api/v1/chatom/forum/search");
    expect(url.searchParams.get("q")).toBe("needle");
    expect(url.searchParams.get("category")).toBe("help");
    expect(url.searchParams.get("tag")).toBe("bug");
    expect(url.searchParams.get("author")).toBe("9");
    expect(url.searchParams.get("solved")).toBe("true");
    expect(url.searchParams.get("sort")).toBe("relevance");
    expect(url.searchParams.get("cursor")).toBe("c");
    expect(url.searchParams.get("limit")).toBe("15");
    expect(result.meta.next_cursor).toBe("SNEXT");
    expect(result.data[0]?.is_accepted).toBe(true);
  });

  it("sends solved=false explicitly (a real facet, not omitted)", async () => {
    const { forum, fake } = client([{ json: page([]) }]);
    await forum.search({ solved: false });
    expect(new URL(fake.last().url).searchParams.get("solved")).toBe("false");
  });

  it("omits all query params for a bare search", async () => {
    const { forum, fake } = client([{ json: page([]) }]);
    await forum.search();
    expect(fake.last().url).toBe(`${BASE}/forum/search`);
  });
});

describe("error contract → ChatomApiError (reused transport)", () => {
  it("maps a 403 action_not_allowed on a moderator action", async () => {
    const { forum } = client([
      {
        status: 403,
        json: {
          type: "urn:chatom:problem:action_not_allowed",
          code: "action_not_allowed",
          title: "Failure",
          status: 400,
          detail: "Denied.",
          instance: "/chatom",
        },
      },
    ]);

    const err = await forum
      .hide("01M", { revision: 3 })
      .catch((e: unknown) => e as ChatomApiError);

    expect(err).toBeInstanceOf(ChatomApiError);
    expect((err as ChatomApiError).status).toBe(403);
    expect((err as ChatomApiError).error).toBe("action_not_allowed");
  });

  it("maps a 422 validation failure on createTopic", async () => {
    const { forum } = client([
      {
        status: 422,
        json: {
          type: "urn:chatom:problem:validation_failed",
          title: "Unprocessable Content",
          status: 422,
          code: "validation_failed",
          detail: "The given data was invalid.",
          instance: "/chatom",
          errors: [
            { pointer: "#/title", detail: "The title field is required." },
          ],
        },
      },
    ]);

    const err = await forum
      .createTopic({ title: "", body: "" })
      .catch((e: unknown) => e as ChatomApiError);

    const e = err as ChatomApiError;
    expect(e.status).toBe(422);
    expect(e.isValidation()).toBe(true);
    expect(e.errors?.["#/title"]?.[0]).toContain("required");
  });
});

describe("createForumClient factory", () => {
  it("builds an equivalent client", async () => {
    const fake = makeFetch([{ json: { data: [] } }]);
    const forum = createForumClient({ baseUrl: BASE, fetch: fake.fetch });

    await forum.listTags();

    expect(forum).toBeInstanceOf(ForumClient);
    expect(fake.last().url).toBe(`${BASE}/forum/tags`);
  });

  it("reuses a shared ChatomClient transport, auth, credentials, interceptors, and spaceTransport", async () => {
    const { ChatomClient } = await import("@axiomasoft/chatom");
    const seen: { url: string; headers: Record<string, string>; credentials: RequestCredentials | undefined }[] = [];
    const core = new ChatomClient({
      baseUrl: BASE,
      auth: { Authorization: "Bearer shared-token" },
      credentials: "include",
      spaceTransport: { header: "X-Chatom-Space" },
      onRequest: (ctx) => {
        ctx.headers["X-Shared-Hook"] = "ok";
      },
      fetch: (url, init) => {
        seen.push({
          url,
          headers: { ...((init?.headers ?? {}) as Record<string, string>) },
          credentials: init?.credentials,
        });
        return Promise.resolve(new Response(JSON.stringify({ data: { id: "m1" } }), { status: 201 }));
      },
    });

    const forum = createForumClient({ client: core });
    await forum.reply("ch-1", { body: "Shared reply" });

    expect(seen).toHaveLength(1);
    expect(seen[0]?.url).toBe(`${BASE}/channels/ch-1/messages`);
    expect(seen[0]?.headers.Authorization).toBe("Bearer shared-token");
    expect(seen[0]?.headers["X-Shared-Hook"]).toBe("ok");
    expect(seen[0]?.headers["X-Chatom-Space"]).toBe(DEFAULT_FORUM_SPACE);
    expect(seen[0]?.credentials).toBe("include");

    // Inherits space from shared client unless explicitly overridden.
    const scopedCore = new ChatomClient({
      baseUrl: BASE,
      space: "community",
      fetch: (url, init) => {
        seen.push({
          url,
          headers: { ...((init?.headers ?? {}) as Record<string, string>) },
          credentials: init?.credentials,
        });
        return Promise.resolve(new Response(JSON.stringify({ data: { id: "m2" } }), { status: 201 }));
      },
    });
    const scopedForum = new ForumClient({ client: scopedCore });
    await scopedForum.reply("ch-2", { body: "Community reply" });
    expect(seen[1]?.url).toBe(`${BASE}/channels/ch-2/messages?space=community`);

    // Throws clearly when neither client nor baseUrl is supplied.
    expect(() => new ForumClient({})).toThrow(/requires either `client` or `baseUrl`/);
  });
});

