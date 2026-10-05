import { describe, expect, it } from "vitest";

import { ChatomClient } from "../client.js";
import { ChatomStore } from "../store.js";
import {
  BackoffScheduler,
  reconcileChannelAfterReconnect,
  sendOptimistic,
} from "../optimistic.js";
import { makeFetch } from "./helpers.js";
import type { Message } from "../types.js";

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
    reply_count: 0,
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
