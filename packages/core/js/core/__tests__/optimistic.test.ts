import { afterEach, describe, expect, it, vi } from "vitest";

import { ChatomChat } from "../chat.js";
import { ChatomClient } from "../client.js";
import { ChatomStore } from "../store.js";
import {
  BackoffScheduler,
  defaultClientMessageId,
  reconcileChannelAfterReconnect,
  retryOptimistic,
  sendOptimistic,
} from "../optimistic.js";
import { makeFetch } from "./helpers.js";
import type { Message, SendMessageInput } from "../types.js";

const BASE = "https://app.test/api/v1/chatom";

function serverMessage(over: Partial<Message> & Pick<Message, "id">): Message {
  return {
    content: null,
    nodes: [],
    position: 0,
    revision: 1,
    viewer_state: null,

    channel_id: "c",
    sender: { type: "user", id: "42" },
    type: "regular",
    status: "sent",
    body: "hi",
    silent: false,
    reply_to_id: null,
    parent_id: null,
    reaction_summary: null,
    client_message_id: null,
    extra_data: null,
    edited_at: null,
    created_at: "2026-06-30T10:00:00.000Z",
    updated_at: "2026-01-01T00:00:00Z",
    extra: null,
    ...over,
  };
}

describe("sendOptimistic", () => {
  it("inserts a pending placeholder then reconciles on the 201", async () => {
    const fake = makeFetch([
      {
        status: 201,
        json: { data: serverMessage({ id: "server-1", client_message_id: "cmid-x" }) },
      },
    ]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = new ChatomStore();

    const handle = sendOptimistic(
      client,
      store,
      "c",
      { body: "hi" },
      {
        senderId: "42",
        generateId: () => "cmid-x",
      },
    );

    // pending placeholder visible immediately
    expect(store.messages("c")).toHaveLength(1);
    expect(store.messages("c")[0]?._local?.status).toBe("pending");
    expect(handle.clientMessageId).toBe("cmid-x");

    await handle.result;

    const list = store.messages("c");
    expect(list).toHaveLength(1);
    expect(list[0]?.id).toBe("server-1");
    expect(list[0]?._local).toBeUndefined();
    // client_message_id was threaded into the request body
    expect(fake.last().body).toEqual({
      body: "hi",
      client_message_id: "cmid-x",
    });
  });

  it("dedups when the broadcast arrives before the 201 (same client_message_id)", async () => {
    const fake = makeFetch([
      {
        status: 201,
        json: serverMessage({ id: "server-2", client_message_id: "cmid-y" }),
      },
    ]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = new ChatomStore();

    const handle = sendOptimistic(
      client,
      store,
      "c",
      { body: "race" },
      {
        senderId: "42",
        generateId: () => "cmid-y",
      },
    );

    // Broadcast races ahead of the HTTP response and reconciles first.
    store.reconcileMessage(
      "c",
      serverMessage({ id: "server-2", client_message_id: "cmid-y" }),
    );
    expect(store.messages("c")).toHaveLength(1);
    expect(store.messages("c")[0]?.id).toBe("server-2");

    await handle.result; // 201 reconcile is now idempotent

    expect(store.messages("c")).toHaveLength(1);
    expect(store.messages("c")[0]?.id).toBe("server-2");
  });

  it("marks the placeholder failed on a send error", async () => {
    const fake = makeFetch([
      {
        status: 422,
        json: {
          type: "urn:chatom:problem:validation_failed",
          title: "Unprocessable Content",
          status: 422,
          code: "validation_failed",
          detail: "invalid",
          instance: "/chatom",
          errors: [{ pointer: "#/body", detail: "required" }],
        },
      },
    ]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = new ChatomStore();

    const handle = sendOptimistic(
      client,
      store,
      "c",
      { body: "" },
      {
        senderId: "42",
        generateId: () => "cmid-z",
      },
    );

    await expect(handle.result).rejects.toBeTruthy();
    expect(store.messages("c")[0]?._local?.status).toBe("failed");
  });
});

describe("optimistic retry and timer boundaries", () => {
  afterEach(() => { vi.unstubAllGlobals(); vi.restoreAllMocks(); vi.useRealTimers(); });

  it("uses UUIDs when available and a fallback when crypto is absent", () => {
    vi.stubGlobal("crypto", { randomUUID: () => "uuid-message" });
    expect(defaultClientMessageId()).toBe("uuid-message");
    vi.stubGlobal("crypto", {});
    expect(defaultClientMessageId()).toMatch(/^cmid_[a-z0-9]+_[a-z0-9]+$/);
  });

  it("preserves explicit local metadata and reuses the id across failed and empty retries", async () => {
    const fake = makeFetch([{ status: 503 }, { status: 503 }, { status: 204 }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = new ChatomStore();
    const generateId = vi.fn(() => "unused");
    const handle = sendOptimistic(client, store, "c", { client_message_id: "explicit", type: "system", silent: true, reply_to_id: "reply", parent_id: "parent", extra_data: { flag: true } }, { senderId: "42", generateId, space: "team" });
    expect(generateId).not.toHaveBeenCalled();
    expect(store.messages("c")[0]).toMatchObject({ body: null, type: "system", silent: true, reply_to_id: "reply", parent_id: "parent", extra_data: { flag: true } });
    await expect(handle.result).rejects.toThrow();
    const second = retryOptimistic(client, store, "c", "explicit", { senderId: "42", space: "team" });
    await expect(second?.result).rejects.toThrow();
    expect(store.messages("c")[0]?._local?.status).toBe("failed");
    const third = retryOptimistic(client, store, "c", "explicit", { senderId: "42" });
    await expect(third?.result).resolves.toBeUndefined();
    expect(store.messages("c")[0]?._local?.status).toBe("pending");
    expect(fake.last().body).toEqual(fake.calls[0]?.body);
    expect(fake.last().url).toBe(fake.calls[0]?.url);
    expect(retryOptimistic(client, store, "c", "absent", { senderId: "42" })).toBeUndefined();
  });

  it("retries the complete immutable rich input after a lost response", async () => {
    const fake = makeFetch([{ status: 503 }, { status: 201, json: { data: serverMessage({ id: "committed", client_message_id: "rich" }) } }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch, space: "team" });
    const store = new ChatomStore();
    const input: SendMessageInput = {
      content: { schemaVersion: 1, type: "doc", content: [{ type: "paragraph", content: [{ type: "text", text: "original" }] }] },
      silent: true, reply_to_id: "reply", parent_id: "parent", extra_data: { nested: { value: "original" } },
      mentions: ["mentioned"], attachments: [{ type: "document", url: "staged-attachment", size_bytes: 5, meta: { original: true } }],
    };
    const original = structuredClone(input);
    const first = sendOptimistic(client, store, "c", input, { senderId: "42", generateId: () => "rich" });
    // The caller may keep editing the draft before the first asynchronous transport starts.
    if (input.content) input.content.content.length = 0;
    ((input.extra_data as Record<string, unknown>).nested as { value: string }).value = "mutated";
    input.extra_data = { changed: true };
    expect(store.messages("c")[0]?.extra_data).toEqual({ nested: { value: "original" } });
    // Retrying while still pending is a no-op.
    expect(retryOptimistic(client, store, "c", "rich", { senderId: "42" })).toBeUndefined();
    await expect(first.result).rejects.toThrow();
    const retry = retryOptimistic(client, store, "c", "rich", { senderId: "42" });
    await expect(retry?.result).resolves.toMatchObject({ id: "committed" });
    expect(fake.calls.map((call) => call.body)).toEqual([
      { ...original, client_message_id: "rich" }, { ...original, client_message_id: "rich" },
    ]);
    expect(fake.calls.map((call) => call.url)).toEqual([`${BASE}/channels/c/messages?space=team`, `${BASE}/channels/c/messages?space=team`]);
    expect(store.messages("c").map((message) => message.id)).toEqual(["committed"]);
  });

  it("retries in the ChatomChat space when it overrides the client default", async () => {
    const fake = makeFetch([{ status: 503 }, { status: 201, json: serverMessage({ id: "confirmed", client_message_id: "key" }) }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch, space: "one" });
    const chat = new ChatomChat({ client, space: "two", userId: "42", generateId: () => "key" });
    const channel = chat.channel("c");
    const first = channel.send({ body: "original", silent: true });
    await expect(first.result).rejects.toThrow();
    const before = chat.store.snapshot();
    expect(retryOptimistic(client, chat.store, "c", "key", { senderId: "42", space: "three" })).toBeUndefined();
    expect(retryOptimistic(client, chat.store, "c", "key", { senderId: "42" })).toBeUndefined();
    expect(fake.calls).toHaveLength(1);
    expect(chat.store.snapshot()).toBe(before);
    expect(chat.store.messages("c")[0]?._local?.status).toBe("failed");

    const retry = channel.retry(first.localId);
    expect(retry?.localId).toBe(first.localId);
    expect(retry?.clientMessageId).toBe(first.clientMessageId);
    await expect(retry?.result).resolves.toMatchObject({ id: "confirmed" });
    expect(fake.calls.map((call) => call.url)).toEqual([
      `${BASE}/channels/c/messages?space=two`, `${BASE}/channels/c/messages?space=two`,
    ]);
    expect(fake.calls.map((call) => call.body)).toEqual([
      { body: "original", silent: true, client_message_id: "key" },
      { body: "original", silent: true, client_message_id: "key" },
    ]);
    expect(chat.store.messages("c").map(({ id }) => id)).toEqual(["confirmed"]);
  });

  it("leaves older or damaged local rows untouched when their original request is unavailable", () => {
    const fake = makeFetch([]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = new ChatomStore();
    for (const body of [undefined, "not-json", "null", JSON.stringify({ client_message_id: "another-key" })]) {
      store.insertOptimistic({ ...serverMessage({ id: "older", client_message_id: "older" }),
        _local: { status: "failed", clientMessageId: "older", ...(body !== undefined ? { request: { body } } : {}) },
      });
      const before = store.snapshot();
      expect(retryOptimistic(client, store, "c", "older", { senderId: "42" })).toBeUndefined();
      expect(store.snapshot()).toBe(before);
    }
    expect(fake.calls).toEqual([]);
  });

  it("does not move an existing client key into another query space", async () => {
    const fake = makeFetch([{ status: 503 }, { status: 503 }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = new ChatomStore();
    await expect(sendOptimistic(client, store, "c", { body: "original" }, { senderId: "42", generateId: () => "key" }).result).rejects.toThrow();
    const before = store.snapshot();
    expect(retryOptimistic(client, store, "c", "key", { senderId: "42", space: "two" })).toBeUndefined();
    const other = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch, space: "different" });
    expect(retryOptimistic(other, store, "c", "key", { senderId: "42" })).toBeUndefined();
    expect(store.snapshot()).toBe(before);
    expect(fake.calls).toHaveLength(1);
    await expect(sendOptimistic(client, store, "c", { body: "spaced" }, { senderId: "42", generateId: () => "spaced-key", space: "team" }).result).rejects.toThrow();
    expect(retryOptimistic(other, store, "c", "spaced-key", { senderId: "42" })).toBeUndefined();
    expect(fake.calls).toHaveLength(2);
    expect(store.messages("c")[0]?._local?.status).toBe("failed");
  });

  it("returns a failed handle rather than throwing synchronously for a non-JSON draft", async () => {
    const fake = makeFetch([]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = new ChatomStore();
    const handle = sendOptimistic(client, store, "c", { extra_data: { unsupported: 1n } }, { senderId: "42", generateId: () => "invalid" });
    await expect(handle.result).rejects.toThrow();
    expect(store.messages("c")[0]?._local?.status).toBe("failed");
    expect(fake.calls).toEqual([]);
  });

  it("retains a pending message for a later broadcast when the POST body is empty", async () => {
    const fake = makeFetch([{ status: 204 }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = new ChatomStore();
    const handle = sendOptimistic(client, store, "c", { body: "hello" }, { senderId: "42", generateId: () => "pending" });
    await expect(handle.result).resolves.toBeUndefined();
    expect(store.messages("c")[0]?._local?.status).toBe("pending");
    store.reconcileMessage("c", serverMessage({ id: "landed", client_message_id: "pending" }));
    expect(store.messages("c").map((message) => message.id)).toEqual(["landed"]);
  });

  it("cancels pending real timers, resets attempts and bounds jitter", () => {
    vi.useFakeTimers();
    const action = vi.fn();
    const scheduler = new BackoffScheduler({ initialDelay: 100, maxDelay: 200, jitter: 0.25 });
    vi.spyOn(Math, "random").mockReturnValue(0);
    expect(scheduler.nextDelay()).toBe(75);
    scheduler.schedule(action);
    expect(scheduler.attempts()).toBe(1);
    vi.spyOn(Math, "random").mockReturnValue(1);
    expect(scheduler.nextDelay()).toBe(250);
    scheduler.schedule(action);
    vi.advanceTimersByTime(249);
    expect(action).not.toHaveBeenCalled();
    vi.advanceTimersByTime(1);
    expect(action).toHaveBeenCalledOnce();
    scheduler.schedule(action); scheduler.cancel(); scheduler.cancel();
    vi.runAllTimers();
    expect(action).toHaveBeenCalledOnce();
    scheduler.reset();
    expect(scheduler.attempts()).toBe(0);
    expect(scheduler.nextDelay()).toBe(125);
  });
});

describe("BackoffScheduler", () => {
  it("produces exponential delays capped at maxDelay", () => {
    const calls: number[] = [];
    const scheduler = new BackoffScheduler({
      initialDelay: 1000,
      factor: 2,
      maxDelay: 8000,
      jitter: 0,
      setTimeoutFn: (_cb, ms) => {
        calls.push(ms);
        return 0;
      },
      clearTimeoutFn: () => { /* No operation is required for this lifecycle callback. */ },
    });

    for (let i = 0; i < 6; i += 1) {
      scheduler.schedule(() => { /* No operation is required for this lifecycle callback. */ });
    }
    expect(calls).toEqual([1000, 2000, 4000, 8000, 8000, 8000]);
  });

  it("resets back to the initial delay after a successful connect", () => {
    const calls: number[] = [];
    const scheduler = new BackoffScheduler({
      initialDelay: 1000,
      jitter: 0,
      setTimeoutFn: (_cb, ms) => {
        calls.push(ms);
        return 0;
      },
      clearTimeoutFn: () => { /* No operation is required for this lifecycle callback. */ },
    });
    scheduler.schedule(() => { /* No operation is required for this lifecycle callback. */ });
    scheduler.schedule(() => { /* No operation is required for this lifecycle callback. */ });
    scheduler.reset();
    scheduler.schedule(() => { /* No operation is required for this lifecycle callback. */ });
    expect(calls).toEqual([1000, 2000, 1000]);
  });

  it("fires the scheduled action through an injected timer", () => {
    let queued: (() => void) | undefined;
    let ran = false;
    const scheduler = new BackoffScheduler({
      setTimeoutFn: (cb) => {
        queued = cb;
        return 1;
      },
      clearTimeoutFn: () => { /* No operation is required for this lifecycle callback. */ },
    });
    scheduler.schedule(() => {
      ran = true;
    });
    expect(ran).toBe(false);
    queued?.();
    expect(ran).toBe(true);
  });
});

describe("reconcileChannelAfterReconnect", () => {
  it("reloads the freshest page and merges missed messages without dups", async () => {
    const store = new ChatomStore();
    // Already have one message from before the disconnect.
    store.upsertMessage(
      serverMessage({ id: "m1", created_at: "2026-06-30T10:00:00.000Z" }),
    );

    const fake = makeFetch([
      {
        json: {
          data: [
            serverMessage({ id: "m3", created_at: "2026-06-30T10:02:00.000Z" }),
            serverMessage({ id: "m2", created_at: "2026-06-30T10:01:00.000Z" }),
            serverMessage({ id: "m1", created_at: "2026-06-30T10:00:00.000Z" }),
          ],
          links: { first: null, last: null, prev: null, next: null },
          meta: {
            path: "",
            per_page: 50,
            next_cursor: null,
            prev_cursor: null,
          },
        },
      },
    ]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });

    await reconcileChannelAfterReconnect(client, store, "c", { limit: 50 });

    // m2/m3 recovered, m1 not duplicated, order newest-first.
    expect(store.messages("c").map((m) => m.id)).toEqual(["m3", "m2", "m1"]);
  });
});
