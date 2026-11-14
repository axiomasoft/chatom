import { eventEnvelope } from "../__tests__/eventEnvelope.js";
/**
 * Client tests — extension interactivity round-trip:
 *   - `applyExtensionUpdated` updates `nodes[]` by instanceId, creates a
 *     missing entry, and is idempotent;
 *   - `nodes.action` POSTs the snake_case body to the action endpoint and
 *     returns the `{ data }` projected state;
 *   - `dispatchExtensionAction` applies optimistically then reconciles from the
 *     REST projected state;
 *   - the actor's OWN actor-tagged `extension.updated` echo (same
 *     idempotency_key) is NOT double-applied, while ANOTHER actor's update IS;
 *   - a failed action REVERTS the optimistic state.
 */
import { afterEach, describe, expect, it, vi } from "vitest";

import { ChatomClient } from "../client.js";
import { ChatomStore } from "../store.js";
import { defaultIdempotencyKey, dispatchExtensionAction } from "../extensionActions.js";
import { applyEvent } from "../realtime.js";
import { makeFetch } from "./helpers.js";
import type { Message, MessageExtension } from "../types.js";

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

function counterExtension(votes: number): MessageExtension {
  return {
    status: "ok",
    reason: null,

    type: "test.counter",
    version: 1,
    instanceId: "ext-1",
    fallbackText: "🔢 counter",
    data: { count: votes },
  };
}

/** Seed a store with a single message carrying one extension instance. */
function seed(nodes: MessageExtension[] = [counterExtension(0)]): ChatomStore {
  const store = new ChatomStore();
  store.upsertMessage(serverMessage({ id: "m-1", nodes }));
  return store;
}

function extOf(
  store: ChatomStore,
  instanceId: string,
): MessageExtension | undefined {
  return store
    .messages("c")
    .find((m) => m.id === "m-1")
    ?.nodes.find((e) => e.instanceId === instanceId);
}

describe("ChatomStore.applyExtensionUpdated", () => {
  it("replaces data and bumps version on the matching instanceId", () => {
    const store = seed();
    store.applyExtensionUpdated({
      channelId: "c",
      messageId: "m-1",
      instanceId: "ext-1",
      version: 2,
      data: { count: 5 },
    });
    const e = extOf(store, "ext-1");
    expect(e?.version).toBe(2);
    expect(e?.data).toEqual({ count: 5 });
    // The slug/fallback of the existing entry are preserved on update.
    expect(e?.type).toBe("test.counter");
    expect(e?.fallbackText).toBe("🔢 counter");
  });

  it("creates the entry when the instanceId is absent (first state via broadcast)", () => {
    const store = seed([]);
    store.applyExtensionUpdated({
      channelId: "c",
      messageId: "m-1",
      instanceId: "ext-new",
      version: 1,
      data: { count: 1 },
      type: "test.counter",
      fallbackText: "🔢",
    });
    const e = extOf(store, "ext-new");
    expect(e).toBeDefined();
    expect(e?.data).toEqual({ count: 1 });
    expect(e?.type).toBe("test.counter");
  });

  it("is idempotent — the same patch applied twice converges", () => {
    const store = seed();
    const patch = {
      channelId: "c",
      messageId: "m-1",
      instanceId: "ext-1",
      version: 3,
      data: { count: 9 },
    } as const;
    store.applyExtensionUpdated(patch);
    const first = store.snapshot();
    store.applyExtensionUpdated(patch);
    const second = store.snapshot();
    // Same resolved data, and only one entry (no duplicate append).
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 9 });
    expect(store.messages("c").find((m) => m.id === "m-1")?.nodes).toHaveLength(
      1,
    );
    // Structural share: data is equal both times.
    expect(first.messages.c?.["m-1"]?.nodes).toEqual(
      second.messages.c?.["m-1"]?.nodes,
    );
  });

  it("is a no-op when the message is unknown", () => {
    const store = seed();
    const before = store.snapshot();
    store.applyExtensionUpdated({
      channelId: "c",
      messageId: "missing",
      instanceId: "ext-1",
      version: 2,
      data: { count: 5 },
    });
    expect(store.snapshot()).toBe(before);
  });
});

describe("client.nodes.action", () => {
  it("POSTs the snake_case body to the action endpoint and returns { data }", async () => {
    const fake = makeFetch([{ status: 200, json: { data: { count: 7 } } }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });

    const res = await client.nodes.action("m-1", "ext-1", {
      actionId: "increment",
      value: 1,
      idempotencyKey: "idmp-x",
    });

    expect(res).toEqual({ data: { count: 7 } });
    const call = fake.last();
    expect(call.method).toBe("POST");
    expect(call.url).toContain("/messages/m-1/nodes/ext-1/actions");
    expect(call.body).toEqual({
      action_id: "increment",
      value: 1,
      idempotency_key: "idmp-x",
    });
  });
});

describe("dispatchExtensionAction — optimistic + reconcile", () => {
  it("applies optimistically, then reconciles from the projected state", async () => {
    const fake = makeFetch([{ status: 200, json: { data: { count: 10 } } }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = seed([counterExtension(3)]);

    const dispatch = dispatchExtensionAction(
      client,
      store,
      "c",
      "m-1",
      "ext-1",
      {
        actionId: "increment",
        value: 1,
        optimistic: (cur) => ({ count: ((cur.count as number)) + 1 }),
        idempotencyKey: "idmp-1",
        generateId: () => "idmp-1",
      },
    );

    // Optimistic value is visible immediately (3 → 4).
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 4 });

    const data = await dispatch.result;
    // Reconciled from the server's projected state (10).
    expect(data).toEqual({ count: 10 });
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 10 });
  });

  it("does NOT double-apply the actor's OWN echo (same idempotency_key)", async () => {
    const fake = makeFetch([{ status: 200, json: { data: { count: 4 } } }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = seed([counterExtension(3)]);

    const dispatch = dispatchExtensionAction(
      client,
      store,
      "c",
      "m-1",
      "ext-1",
      {
        actionId: "increment",
        value: 1,
        optimistic: (cur) => ({ count: ((cur.count as number)) + 1 }),
        idempotencyKey: "idmp-1",
        generateId: () => "idmp-1",
      },
    );
    await dispatch.result;
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 4 });

    // The actor's OWN actor-tagged echo arrives. It must be SKIPPED (the local
    // state already reflects the REST projected state), not re-applied — even
    // though its aggregate `data` (count 4) would otherwise overwrite cleanly.
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m-1",
      channel_id: "c",
      instance_id: "ext-1",
      type: "test.counter",
      version: 9,
      data: { count: 999 }, // a value the own-echo must NOT apply
      actor: { type: "user", id: "42" },
      idempotency_key: "idmp-1",
    }));
    // Still the reconciled value — the own echo was deduped.
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 4 });
  });

  it("DOES apply another actor's update (different idempotency_key)", async () => {
    const fake = makeFetch([{ status: 200, json: { data: { count: 4 } } }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = seed([counterExtension(3)]);

    const dispatch = dispatchExtensionAction(
      client,
      store,
      "c",
      "m-1",
      "ext-1",
      {
        actionId: "increment",
        value: 1,
        optimistic: (cur) => ({ count: ((cur.count as number)) + 1 }),
        idempotencyKey: "idmp-mine",
        generateId: () => "idmp-mine",
      },
    );
    await dispatch.result;
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 4 });

    // ANOTHER actor's update — different key → applied, aggregate moves to 5.
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m-1",
      channel_id: "c",
      instance_id: "ext-1",
      type: "test.counter",
      version: 10,
      data: { count: 5 },
      actor: { type: "user", id: "u-anna" },
      idempotency_key: "idmp-anna",
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5 });
  });

  it("REVERTS the optimistic state on a failed action", async () => {
    const fake = makeFetch([
      {
        status: 403,
        json: {
          type: "urn:chatom:problem:action_not_allowed",
          code: "action_not_allowed",
          title: "Failure",
          status: 400,
          detail: "nope",
          instance: "/chatom",
        },
      },
    ]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = seed([counterExtension(3)]);

    const dispatch = dispatchExtensionAction(
      client,
      store,
      "c",
      "m-1",
      "ext-1",
      {
        actionId: "increment",
        value: 1,
        optimistic: (cur) => ({ count: ((cur.count as number)) + 1 }),
        idempotencyKey: "idmp-bad",
        generateId: () => "idmp-bad",
      },
    );
    // Optimistic bump shown.
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 4 });

    await expect(dispatch.result).rejects.toThrow();
    // Reverted to the pre-action data + version.
    const e = extOf(store, "ext-1");
    expect(e?.data).toEqual({ count: 3 });
    expect(e?.version).toBe(1);
  });
});

describe("action edge cases", () => {
  afterEach(() => { vi.unstubAllGlobals(); vi.restoreAllMocks(); });

  it("generates secure default keys and provides a usable fallback without crypto", () => {
    vi.stubGlobal("crypto", { randomUUID: () => "uuid-action" });
    expect(defaultIdempotencyKey()).toBe("uuid-action");
    vi.stubGlobal("crypto", undefined);
    expect(defaultIdempotencyKey()).toMatch(/^idmp_[a-z0-9]+_[a-z0-9]+$/);
  });

  it("dispatches without an optimistic reducer and uses its generated key before HTTP", async () => {
    const fake = makeFetch([{ json: { data: { count: 8 } } }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = seed();
    const generateId = vi.fn(() => "generated-key");
    const dispatch = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "read", generateId, space: "team" });
    expect(generateId).toHaveBeenCalledOnce();
    expect(store.isOwnExtensionAction("generated-key")).toBe(true);
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 0 });
    await expect(dispatch.result).resolves.toEqual({ count: 8 });
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 8 });
    expect(fake.last().body).toEqual({ action_id: "read", idempotency_key: "generated-key" });
    expect(new URL(fake.last().url).searchParams.get("space")).toBe("team");
  });

  it("starts a previously unseen instance from empty data and reconciles absent projected data", async () => {
    const fake = makeFetch([{ json: {} }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = seed([]);
    const optimistic = vi.fn(() => ({ count: 1 }));
    const dispatch = dispatchExtensionAction(client, store, "c", "m-1", "new", { actionId: "start", optimistic, idempotencyKey: "start-key" });
    expect(optimistic).toHaveBeenCalledWith({});
    expect(extOf(store, "new")?.data).toEqual({ count: 1 });
    await expect(dispatch.result).resolves.toEqual({});
    expect(extOf(store, "new")?.data).toEqual({});
    expect(extOf(store, "new")?.version).toBe(2);
  });

  it("passes errors through without changing state when no optimistic mutation occurred", async () => {
    const failure = new Error("offline");
    const client = new ChatomClient({ baseUrl: BASE, fetch: () => Promise.reject(failure) });
    const store = seed();
    const before = store.messages("c")[0]?.nodes;
    const dispatch = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "read", idempotencyKey: "failed" });
    await expect(dispatch.result).rejects.toBe(failure);
    expect(store.messages("c")[0]?.nodes).toBe(before);
  });

  it("keeps missing messages absent after success and rollback", async () => {
    const fake = makeFetch([{ json: { data: { count: 2 } } }, { status: 503 }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const store = new ChatomStore();
    const first = dispatchExtensionAction(client, store, "absent", "missing", "new", { actionId: "start", idempotencyKey: "first" });
    await expect(first.result).resolves.toEqual({ count: 2 });
    const second = dispatchExtensionAction(client, store, "absent", "missing", "new", { actionId: "start", idempotencyKey: "second", optimistic: () => ({ count: 1 }) });
    await expect(second.result).rejects.toThrow();
    expect(store.messages("absent")).toEqual([]);
  });
});

describe("concurrent actions on one instance", () => {
  it.each(["success", "failure"] as const)("orders HTTP writes and preserves later optimism after an earlier %s", async (outcome) => {
    let resolve!: (value: { data: { count: number } }) => void;
    let reject!: (reason: Error) => void;
    const firstResponse = new Promise<{ data: { count: number } }>((yes, no) => { resolve = yes; reject = no; });
    let resolveSecond!: (value: { data: { count: number } }) => void;
    const secondResponse = new Promise<{ data: { count: number } }>((yes) => { resolveSecond = yes; });
    const client = new ChatomClient({ baseUrl: BASE });
    const action = vi.spyOn(client.nodes, "action").mockReturnValueOnce(firstResponse).mockReturnValueOnce(secondResponse);
    const store = seed();
    const first = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "first", optimistic: (cur) => ({ count: Number(cur.count) + 1 }) });
    const second = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "second", optimistic: (cur) => ({ count: Number(cur.count) + 1 }) });
    // Both clicks are visible immediately, while B cannot reach the server ahead of A.
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 2 });
    await Promise.resolve();
    expect(action).toHaveBeenCalledTimes(1);
    expect(store.isOwnExtensionAction("first")).toBe(true);
    expect(store.isOwnExtensionAction("second")).toBe(true);
    if (outcome === "success") {
      resolve({ data: { count: 4 } });
      await expect(first.result).resolves.toEqual({ count: 4 });
      // Pending B is rebased onto A's actual result, not its initial optimism.
      expect(extOf(store, "ext-1")?.data).toEqual({ count: 5 });
    } else {
      const failure = new Error("first request failed");
      const rejection = expect(first.result).rejects.toBe(failure);
      reject(failure);
      await rejection;
      expect(extOf(store, "ext-1")?.data).toEqual({ count: 1 });
    }
    resolveSecond({ data: { count: 9 } });
    await expect(second.result).resolves.toEqual({ count: 9 });
    expect(action).toHaveBeenCalledTimes(2);
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 9 });
    for (const key of ["first", "second"]) {
      applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
        message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter",
        version: 1, data: { count: -1 }, idempotency_key: key,
      }));
    }
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 9 });
  });

  it("rolls a failed queued action back to the preceding server result and accepts a later action", async () => {
    let resolveFirst!: (value: { data: { count: number } }) => void;
    let rejectSecond!: (reason: Error) => void;
    const firstResponse = new Promise<{ data: { count: number } }>((resolve) => { resolveFirst = resolve; });
    const secondResponse = new Promise<{ data: { count: number } }>((_resolve, reject) => { rejectSecond = reject; });
    const client = new ChatomClient({ baseUrl: BASE });
    const action = vi.spyOn(client.nodes, "action").mockReturnValueOnce(firstResponse).mockReturnValueOnce(secondResponse).mockResolvedValue({ data: { count: 8 } });
    const store = seed();
    const increment = { actionId: "increment", optimistic: (cur: Record<string, unknown>) => ({ count: Number(cur.count) + 1 }) };
    const first = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", increment);
    const second = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", increment);
    resolveFirst({ data: { count: 6 } });
    await first.result;
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 7 });
    const failure = new Error("second failed");
    const rejected = expect(second.result).rejects.toBe(failure);
    rejectSecond(failure);
    await rejected;
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 6 });
    const third = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", increment);
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 7 });
    await expect(third.result).resolves.toEqual({ count: 8 });
    expect(action).toHaveBeenCalledTimes(3);
  });

  it("captures each queued request before the caller reuses the options object", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    const action = vi.spyOn(client.nodes, "action").mockResolvedValue({ data: { count: 1 } });
    const store = seed();
    const options = { actionId: "first", value: "a", space: "original" };
    const first = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", options);
    options.actionId = "second";
    options.value = "b";
    const second = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", options);
    options.actionId = "unused";
    options.value = "c";
    options.space = "changed";
    await Promise.all([first.result, second.result]);
    expect(action.mock.calls.map((call) => [call[2].actionId, call[2].value, call[3]?.space])).toEqual([
      ["first", "a", "original"], ["second", "b", "original"],
    ]);
  });

  it("does not queue an unrelated instance behind a pending action", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    const action = vi.spyOn(client.nodes, "action").mockImplementation((_message, instance) => instance === "ext-1" ? new Promise(() => undefined) : Promise.resolve({ data: { count: 2 } }));
    const store = seed([counterExtension(0), { ...counterExtension(0), instanceId: "ext-2" }]);
    dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment" });
    const other = dispatchExtensionAction(client, store, "c", "m-1", "ext-2", { actionId: "increment" });
    await expect(other.result).resolves.toEqual({ count: 2 });
    expect(action).toHaveBeenCalledTimes(2);
  });
});
