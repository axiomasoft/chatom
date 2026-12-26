import { describe, expect, it, vi } from "vitest";

import { ChatomApiError, ChatomClient, createChatomClient } from "../index.js";
import { makeFetch } from "./helpers.js";

const BASE = "https://app.test/api/v1/chatom";

function client(
  responses: Parameters<typeof makeFetch>[0],
  options?: Partial<ConstructorParameters<typeof ChatomClient>[0]>,
) {
  const fake = makeFetch(responses);
  const chat = new ChatomClient({
    baseUrl: BASE,
    fetch: fake.fetch,
    auth: { Authorization: "Bearer t0ken", "X-Chatom-Actor": "42" },
    ...options,
  });
  return { chat, fake };
}

describe("auth headers", () => {
  it("sends injected auth headers + Accept on every request", async () => {
    const { chat, fake } = client([{ json: { id: "01J", type: "group" } }]);

    await chat.channels.get("01J");

    const req = fake.last();
    expect(req.headers.Authorization).toBe("Bearer t0ken");
    expect(req.headers["X-Chatom-Actor"]).toBe("42");
    expect(req.headers.Accept).toBe("application/json");
  });

  it("resolves an async auth factory per request", async () => {

    let n = 0;
    const fake = makeFetch([{ json: {} }, { json: {} }]);
    const chat = new ChatomClient({
      baseUrl: BASE,
      fetch: fake.fetch,
      auth:  () => Promise.resolve(({ "X-Chatom-Actor": String(++n) })),
    });

    await chat.presence.heartbeat();
    await chat.presence.heartbeat();

    expect(fake.calls[0]?.headers["X-Chatom-Actor"]).toBe("1");
    expect(fake.calls[1]?.headers["X-Chatom-Actor"]).toBe("2");
  });
});

describe("channels.create", () => {
  it("POSTs to /channels with the JSON body and Content-Type", async () => {
    const created = { id: "01J", type: "group", name: "Launch" };
    const { chat, fake } = client([{ status: 201, json: { data: created } }]);

    const channel = await chat.channels.create({
      type: "group",
      name: "Launch",
      member_ids: ["7", "9"],
    });

    const req = fake.last();
    expect(req.method).toBe("POST");
    expect(req.url).toBe(`${BASE}/channels`);
    expect(req.headers["Content-Type"]).toBe("application/json");
    expect(req.body).toEqual({
      type: "group",
      name: "Launch",
      member_ids: ["7", "9"],
    });
    expect(channel).toEqual(created);
  });
});

describe("channel revision mutations", () => {
  it("sends the observed revision with update, archive, unarchive and delete", async () => {
    const { chat, fake } = client([
      { json: { id: "01J", revision: 2 } },
      { json: { id: "01J", revision: 3 } },
      { json: { id: "01J", revision: 4 } },
      { status: 204 },
    ]);

    await chat.channels.update("01J", { revision: 1, name: "After" });
    expect(fake.last().body).toEqual({ revision: 1, name: "After" });
    await chat.channels.archive("01J", 2);
    expect(fake.last().body).toEqual({ revision: 2 });
    await chat.channels.unarchive("01J", 3);
    expect(fake.last().body).toEqual({ revision: 3 });
    await chat.channels.delete("01J", 4);
    expect(fake.last().body).toEqual({ revision: 4 });
  });
});

describe("messages.send", () => {
  it("POSTs to /channels/{id}/messages with the body and parses the resource", async () => {
    const message = { id: "01M", channel_id: "01J", body: "Hi" };
    const { chat, fake } = client([{ status: 201, json: { data: message } }]);

    const result = await chat.messages.send("01J", {
      body: "Hi",
      client_message_id: "c-1",
    });

    const req = fake.last();
    expect(req.method).toBe("POST");
    expect(req.url).toBe(`${BASE}/channels/01J/messages`);
    expect(req.body).toEqual({ body: "Hi", client_message_id: "c-1" });
    expect(result).toEqual(message);
  });
});

describe("messages.get", () => {
  it("GETs /messages/{id} and parses the resource", async () => {
    const message = { id: "01M", channel_id: "01J", body: "Hi" };
    const { chat, fake } = client([{ json: { data: message } }]);

    const result = await chat.messages.get("01M");

    const req = fake.last();
    expect(req.method).toBe("GET");
    expect(req.url).toBe(`${BASE}/messages/01M`);
    expect(result).toEqual(message);
  });
});

describe("messages.list (cursor pagination)", () => {
  it("GETs history with cursor+limit and returns a CursorPage", async () => {
    const page = {
      data: [{ id: "01M", channel_id: "01J", body: "Hi" }],
      links: { first: null, last: null, prev: null, next: "u?cursor=NEXT" },
      meta: {
        path: `${BASE}/channels/01J/messages`,
        per_page: 50,
        next_cursor: "NEXT",
        prev_cursor: null,
      },
    };
    const { chat, fake } = client([{ json: page }]);

    const result = await chat.messages.list("01J", {
      cursor: "abc",
      limit: 25,
    });

    const req = fake.last();
    expect(req.method).toBe("GET");
    const url = new URL(req.url);
    expect(url.pathname).toBe("/api/v1/chatom/channels/01J/messages");
    expect(url.searchParams.get("cursor")).toBe("abc");
    expect(url.searchParams.get("limit")).toBe("25");
    expect(result.meta.next_cursor).toBe("NEXT");
    expect(result.data).toHaveLength(1);
  });

  it("omits undefined query params (first page)", async () => {
    const { chat, fake } = client([
      { json: { data: [], links: {}, meta: {} } },
    ]);

    await chat.messages.list("01J");

    const req = fake.last();
    expect(req.url).toBe(`${BASE}/channels/01J/messages`);
    expect(req.url).not.toContain("cursor");
    expect(req.url).not.toContain("limit");
  });
});

describe("channels.list filters", () => {
  it("threads type, include_archived and space into the query", async () => {
    const { chat, fake } = client(
      [{ json: { data: [], links: {}, meta: {} } }],
      { space: "crm" },
    );

    await chat.channels.list({ type: "group", include_archived: true });

    const url = new URL(fake.last().url);
    expect(url.searchParams.get("type")).toBe("group");
    expect(url.searchParams.get("include_archived")).toBe("true");
    expect(url.searchParams.get("space")).toBe("crm");
  });

  it("lets a per-call space override the client default", async () => {
    const { chat, fake } = client(
      [{ json: { data: [], links: {}, meta: {} } }],
      { space: "crm" },
    );

    await chat.channels.list({ space: "support" });

    expect(new URL(fake.last().url).searchParams.get("space")).toBe("support");
  });
});

describe("reactions.add", () => {
  it("POSTs the emoji to /messages/{id}/reactions", async () => {
    const reaction = { id: "01R", message_id: "01M", emoji: "👍" };
    const { chat, fake } = client([{ status: 201, json: { data: reaction } }]);

    const result = await chat.reactions.add("01M", { emoji: "👍" });

    const req = fake.last();
    expect(req.method).toBe("POST");
    expect(req.url).toBe(`${BASE}/messages/01M/reactions`);
    expect(req.body).toEqual({ emoji: "👍" });
    expect(result).toEqual(reaction);
  });
});

describe("search", () => {
  it("exposes a search page's opaque continuation cursor without changing the flat method", async () => {
    const hits = [{ id: "01M", body: "needle" }];
    const { chat, fake } = client([{ json: { data: hits, meta: { next_cursor: "next-signed" } } }]);
    const page = await chat.channels.searchPage("01J", { q: "needle", cursor: "previous-signed", space: "staff" });
    expect(page.data).toEqual(hits);
    expect(page.meta.next_cursor).toBe("next-signed");
    expect(new URL(fake.last().url).searchParams.get("cursor")).toBe("previous-signed");
    expect(new URL(fake.last().url).searchParams.get("space")).toBe("staff");
  });
  it("GETs hits with q + limit and returns a flat array", async () => {
    const hits = [{ id: "01M", body: "needle" }];
    const { chat, fake } = client([{ json: hits }]);

    const result = await chat.channels.search("01J", {
      q: "needle",
      limit: 10,
    });

    const url = new URL(fake.last().url);
    expect(url.pathname).toBe("/api/v1/chatom/channels/01J/search");
    expect(url.searchParams.get("q")).toBe("needle");
    expect(url.searchParams.get("limit")).toBe("10");
    expect(result).toEqual(hits);
  });

  it("is also reachable via the top-level client.search()", async () => {
    const { chat, fake } = client([{ json: [] }]);
    await chat.search("01J", { q: "x" });
    expect(new URL(fake.last().url).pathname).toBe(
      "/api/v1/chatom/channels/01J/search",
    );
  });
});

describe("mentions.inbox", () => {
  it("GETs /mentions with cursor pagination", async () => {
    const page = {
      data: [{ id: "01N", message_id: "01M" }],
      links: { first: null, last: null, prev: null, next: null },
      meta: { path: "", per_page: 50, next_cursor: null, prev_cursor: null },
    };
    const { chat, fake } = client([{ json: page }]);

    const result = await chat.mentions.inbox({ limit: 20 });

    const url = new URL(fake.last().url);
    expect(url.pathname).toBe("/api/v1/chatom/mentions");
    expect(url.searchParams.get("limit")).toBe("20");
    expect(result.data[0]?.message_id).toBe("01M");
  });
});

describe("reads.mark", () => {
  it("POSTs up_to and parses the unread state", async () => {
    const { chat, fake } = client([
      { json: { channel_id: "01J", unread_count: 0 } },
    ]);

    const result = await chat.reads.mark("01J", { up_to: "01M" });

    const req = fake.last();
    expect(req.method).toBe("POST");
    expect(req.url).toBe(`${BASE}/channels/01J/read`);
    expect(req.body).toEqual({ up_to: "01M" });
    expect(result.unread_count).toBe(0);
  });

  it("unread() reads the count via GET", async () => {
    const { chat, fake } = client([
      { json: { channel_id: "01J", unread_count: 12 } },
    ]);

    const result = await chat.reads.unread("01J");

    expect(fake.last().method).toBe("GET");
    expect(fake.last().url).toBe(`${BASE}/channels/01J/unread`);
    expect(result.unread_count).toBe(12);
  });
});

describe("204 endpoints", () => {
  it("messages.delete sends scope and resolves void on 204", async () => {
    const { chat, fake } = client([{ status: 204 }]);

    await expect(
      chat.messages.delete("01M", { scope: "everyone", revision: 3 }),
    ).resolves.toBeUndefined();

    const url = new URL(fake.last().url);
    expect(fake.last().method).toBe("DELETE");
    expect(url.pathname).toBe("/api/v1/chatom/messages/01M");
    expect(fake.last().body).toEqual({ scope: "everyone", revision: 3 });
  });

  it("typing.start hits the right path with 204", async () => {
    const { chat, fake } = client([{ status: 204 }]);
    await chat.typing.start("01J");
    expect(fake.last().url).toBe(`${BASE}/channels/01J/typing/start`);
  });
});

describe("error contract → ChatomApiError", () => {
  it("maps 403 not_a_member", async () => {
    const { chat } = client([
      {
        status: 403,
        json: {
          type: "urn:chatom:problem:not_a_member",
          code: "not_a_member",
          title: "Failure",
          status: 400,
          detail: "Not a member.",
          instance: "/chatom",
        },
      },
    ]);

    const err = await chat.channels
      .get("01J")
      .catch((e: unknown) => e as ChatomApiError);

    expect(err).toBeInstanceOf(ChatomApiError);
    expect((err as ChatomApiError).status).toBe(403);
    expect((err as ChatomApiError).error).toBe("not_a_member");
    expect((err as ChatomApiError).message).toBe("Not a member.");
  });

  it("maps 404 message_not_found", async () => {
    const { chat } = client([
      {
        status: 404,
        json: {
          type: "urn:chatom:problem:message_not_found",
          code: "message_not_found",
          title: "Failure",
          status: 400,
          detail: "Unknown message.",
          instance: "/chatom",
        },
      },
    ]);

    const err = await chat.messages
      .edit("01M", { body: "x", revision: 1 })
      .catch((e: unknown) => e as ChatomApiError);

    expect((err as ChatomApiError).status).toBe(404);
    expect((err as ChatomApiError).error).toBe("message_not_found");
  });

  it("maps a 422 validation failure with an errors map", async () => {
    const { chat } = client([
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
            { pointer: "#/body", detail: "The body field is required." },
          ],
        },
      },
    ]);

    const err = await chat.messages
      .send("01J", {})
      .catch((e: unknown) => e as ChatomApiError);

    const e = err as ChatomApiError;
    expect(e.status).toBe(422);
    expect(e.isValidation()).toBe(true);
    expect(e.errors?.["#/body"]?.[0]).toContain("required");
  });

  it("captures Retry-After on 429 rate_limit_exceeded", async () => {
    const { chat } = client([
      {
        status: 429,
        json: {
          type: "urn:chatom:problem:rate_limit_exceeded",
          code: "rate_limit_exceeded",
          title: "Failure",
          status: 400,
          detail: "Slow down.",
          instance: "/chatom",
        },
        headers: { "Retry-After": "30", "Content-Type": "application/json" },
      },
    ]);

    const err = await chat.messages
      .send("01J", { body: "spam" })
      .catch((e: unknown) => e as ChatomApiError);

    const e = err as ChatomApiError;
    expect(e.error).toBe("rate_limit_exceeded");
    expect(e.retryAfter).toBe(30);
  });

  it("parses Problem Details error pointers matching Object.prototype properties safely", async () => {
    const { chat } = client([
      {
        status: 422,
        json: {
          type: "urn:chatom:problem:validation_failed",
          title: "Validation failed",
          code: "validation_failed",
          status: 422,
          detail: "Invalid fields.",
          instance: "/chatom",
          errors: [
            { pointer: "constructor", detail: "bad constructor" },
            { pointer: "toString", detail: "bad toString" },
            { pointer: "__proto__", detail: "bad proto" },
            { pointer: "__proto__", detail: "still bad proto" },
          ],
        },
      },
    ]);

    const err = await chat.messages
      .send("01J", { body: "hi" })
      .catch((caught: unknown) => caught);

    expect(err).toBeInstanceOf(ChatomApiError);
    const apiError = err as ChatomApiError;
    expect(apiError.errors).toBeDefined();
    expect(Object.getPrototypeOf(apiError.errors)).toBeNull();
    if (apiError.errors !== undefined) {
      expect(Reflect.get(apiError.errors, "constructor")).toEqual(["bad constructor"]);
      expect(Reflect.get(apiError.errors, "toString")).toEqual(["bad toString"]);
      expect(Reflect.get(apiError.errors, "__proto__")).toEqual(["bad proto", "still bad proto"]);
    }
  });
});

describe("createChatomClient factory", () => {
  it("builds an equivalent client", async () => {
    const fake = makeFetch([{ json: { channel_id: "01J", online: ["42"] } }]);
    const chat = createChatomClient({ baseUrl: BASE, fetch: fake.fetch });

    const result = await chat.presence.online("01J");

    expect(chat).toBeInstanceOf(ChatomClient);
    expect(result.online).toEqual(["42"]);
    expect(fake.last().url).toBe(`${BASE}/channels/01J/online`);
  });
});

describe("remaining endpoint contracts", () => {
  it("encodes actor identifiers and passes membership bodies and space", async () => {
    const member = { member: { type: "agent", id: "bot /1" }, role: "member" };
    const { chat, fake } = client([{ json: { data: member } }, { status: 204 }], { space: "team" });
    expect(await chat.channels.addMember("c /1", { user_id: "bot /1", role: "member" })).toEqual(member);
    expect(fake.last()).toMatchObject({ method: "POST", body: { user_id: "bot /1", role: "member" } });
    expect(fake.last().url).toBe(`${BASE}/channels/c%20%2F1/members?space=team`);
    await expect(chat.channels.removeMember("c /1", "bot /1", { space: "other" })).resolves.toBeUndefined();
    expect(fake.last()).toMatchObject({ method: "DELETE", body: undefined });
    expect(fake.last().url).toBe(`${BASE}/channels/c%20%2F1/members/bot%20%2F1?space=other`);
  });

  it("loads pins as a cursor page and unwraps a single pin resource", async () => {
    const pin = { id: "pin-1", message_id: "m1" };
    const page = { data: [pin], meta: { next_cursor: "next" }, links: {} };
    const { chat, fake } = client([{ json: { data: pin } }, { json: page }, { status: 204 }]);
    expect(await chat.pins.pin("m1")).toEqual(pin);
    expect(fake.last().url).toBe(`${BASE}/messages/m1/pin`);
    expect(await chat.pins.list("c", { limit: 4, cursor: "older", space: "team" })).toEqual(page);
    expect(fake.last().url).toBe(`${BASE}/channels/c/pins?cursor=older&limit=4&space=team`);
    await expect(chat.pins.unpin("m1")).resolves.toBeUndefined();
    expect(fake.last()).toMatchObject({ method: "DELETE", url: `${BASE}/messages/m1/pin` });
  });

  it("uses a supplied AbortSignal and lets fetch propagate cancellation", async () => {
    const controller = new AbortController();
    const failure = new DOMException("Cancelled", "AbortError");
    let captured: AbortSignal | null | undefined;
    const chat = new ChatomClient({ baseUrl: BASE, fetch: (_url, init) => {
      captured = init?.signal;
      return Promise.reject(failure);
    } });
    controller.abort();
    await expect(chat.channels.get("c", { signal: controller.signal })).rejects.toBe(failure);
    expect(captured).toBe(controller.signal);
  });

  it("stops typing", async () => {
    const { chat, fake } = client([{ status: 204 }]);
    await expect(chat.typing.stop("c")).resolves.toBeUndefined();
    expect(fake.last()).toMatchObject({ method: "POST", url: `${BASE}/channels/c/typing/stop` });
  });
});

describe("flexible HTTP transport options", () => {
  it("forwards credentials to fetch and supports per-request override", async () => {
    const seen: (RequestCredentials | undefined)[] = [];
    const fetch = (_url: string, init?: RequestInit) => {
      seen.push(init?.credentials);
      return Promise.resolve(new Response(JSON.stringify({ data: [] }), { status: 200 }));
    };
    const chat = new ChatomClient({ baseUrl: BASE, fetch, credentials: "include" });
    await chat.channels.list();
    await chat.context.http.request("GET", "/channels", { credentials: "same-origin" });
    expect(seen).toEqual(["include", "same-origin"]);
  });

  it("aborts requests after timeoutMs and respects caller signal alongside timeoutMs", async () => {
    vi.useFakeTimers();
    try {
      const fetch = (_url: string, init?: RequestInit) =>
        new Promise<Response>((_resolve, reject) => {
          const fail = () => {
            reject(init?.signal?.reason instanceof Error ? init.signal.reason : new Error("aborted"));
          };
          if (init?.signal?.aborted) {
            fail();
            return;
          }
          init?.signal?.addEventListener("abort", fail, { once: true });
        });

      const chat = new ChatomClient({ baseUrl: BASE, fetch, timeoutMs: 250 });
      const timedOut = chat.channels.get("c1");
      const timeoutAssertion = expect(timedOut).rejects.toThrow(/timed out/i);
      await vi.advanceTimersByTimeAsync(250);
      await timeoutAssertion;

      const caller = new AbortController();
      const cancelled = chat.channels.get("c2", { signal: caller.signal });
      const cancelAssertion = expect(cancelled).rejects.toThrow("caller-stop");
      caller.abort(new Error("caller-stop"));
      await cancelAssertion;
    } finally {
      vi.useRealTimers();
    }
  });

  it("runs onRequest, onResponse, and onError with retry and refreshed auth headers", async () => {
    let token = "expired";
    const seenHeaders: Record<string, string>[] = [];
    const responses: { url: string; method: string; status: number }[] = [];
    const attempts: number[] = [];

    const fetch = (_url: string, init?: RequestInit) => {
      const headers = (init?.headers ?? {}) as Record<string, string>;
      seenHeaders.push({ ...headers });
      if (headers.Authorization === "Bearer expired") {
        return Promise.resolve(new Response(JSON.stringify({ message: "Unauthorized" }), { status: 401 }));
      }
      return Promise.resolve(new Response(JSON.stringify({ data: { id: "c1", name: "General" } }), { status: 200 }));
    };

    const chat = new ChatomClient({
      baseUrl: BASE,
      fetch,
      auth: () => ({ Authorization: `Bearer ${token}` }),
      onRequest: (ctx) => {
        ctx.headers["X-Trace"] = "trace-1";
      },
      onResponse: (res, ctx) => {
        responses.push({ url: ctx.url, method: ctx.method, status: res.status });
      },
      onError: async (error, ctx, retry) => {
        attempts.push(ctx.attempt);
        if (error.status === 401 && ctx.attempt === 1) {
          token = "fresh";
          return retry();
        }
        return undefined;
      },
    });

    const channel = await chat.channels.get("c1");
    expect(channel.id).toBe("c1");
    expect(attempts).toEqual([1]);
    expect(seenHeaders.map((h) => [h.Authorization, h["X-Trace"]])).toEqual([
      ["Bearer expired", "trace-1"],
      ["Bearer fresh", "trace-1"],
    ]);
    expect(responses.map((r) => r.status)).toEqual([401, 200]);

    // Returning void from onError rethrows the ChatomApiError.
    const failing = new ChatomClient({
      baseUrl: BASE,
      fetch: () => Promise.resolve(new Response("boom", { status: 500 })),
      onError: () => undefined,
    });
    await expect(failing.channels.get("c1")).rejects.toMatchObject({ status: 500 });
  });

  it("transmits space via header or omits it according to spaceTransport", async () => {
    const headerCalls: { url: string; headers: Record<string, string> }[] = [];
    const headerClient = new ChatomClient({
      baseUrl: BASE,
      space: "support",
      spaceTransport: { header: "X-Chatom-Space" },
      fetch: (url, init) => {
        headerCalls.push({ url, headers: { ...((init?.headers ?? {}) as Record<string, string>) } });
        return Promise.resolve(new Response(JSON.stringify({ data: { id: "c1" } }), { status: 200 }));
      },
    });

    await headerClient.channels.get("c1");
    await headerClient.channels.get("c1", { space: "billing" });
    expect(headerCalls[0]?.url).toBe(`${BASE}/channels/c1`);
    expect(headerCalls[0]?.headers["X-Chatom-Space"]).toBe("support");
    expect(headerCalls[1]?.url).toBe(`${BASE}/channels/c1`);
    expect(headerCalls[1]?.headers["X-Chatom-Space"]).toBe("billing");

    const noneCalls: { url: string; headers: Record<string, string> }[] = [];
    const noneClient = new ChatomClient({
      baseUrl: BASE,
      space: "subdomain-space",
      spaceTransport: "none",
      fetch: (url, init) => {
        noneCalls.push({ url, headers: { ...((init?.headers ?? {}) as Record<string, string>) } });
        return Promise.resolve(new Response(JSON.stringify({ data: { id: "c1" } }), { status: 200 }));
      },
    });
    await noneClient.channels.get("c1");
    expect(noneCalls[0]?.url).toBe(`${BASE}/channels/c1`);
    expect(noneCalls[0]?.headers["X-Chatom-Space"]).toBeUndefined();
  });
});

