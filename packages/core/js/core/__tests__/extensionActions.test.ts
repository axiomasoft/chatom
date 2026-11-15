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
import { ChatomApiError } from "../http.js";
import { ChatomStore } from "../store.js";
import { defaultIdempotencyKey, dispatchExtensionAction } from "../extensionActions.js";
import { applyEvent } from "../realtime.js";
import { makeFetch } from "./helpers.js";
import type { ExtensionActionResult, Message, MessageExtension } from "../types.js";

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
  it("sends receipt-only replay to its distinct endpoint with the original intent", async () => {
    const fake = makeFetch([{ status: 200, json: { data: { count: 2 } } }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    await client.nodes.replay("m-1", "ext-1", { actionId: "increment", value: 1, idempotencyKey: "same" }, { space: "team" });
    expect(fake.last()).toMatchObject({
      method: "POST",
      url: `${BASE}/messages/m-1/nodes/ext-1/actions/replay?space=team`,
      body: { action_id: "increment", value: 1, idempotency_key: "same" },
    });
  });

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

  it("retains another actor's same-key update until its event id can be classified", async () => {
    let resolveAction!: (value: { data: { count: number }; event_id: string }) => void;
    const response = new Promise<{ data: { count: number }; event_id: string }>((resolve) => { resolveAction = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const replay = vi.spyOn(client.nodes, "replay").mockResolvedValueOnce({ data: { count: 5 }, event_id: "extension.updated:mine" });
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "shared-key" });
    await Promise.resolve();
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter",
      version: 1, data: { count: 5 }, actor: { type: "user", id: "another-actor" }, idempotency_key: "shared-key",
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 0 });
    resolveAction({ data: { count: 1 }, event_id: "extension.updated:mine" });
    await expect(action.result).resolves.toEqual({ count: 5 });
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5 });
    expect(replay).toHaveBeenCalledTimes(1);
  });

  it("does not discard another actor's same-key update after our action completes", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockResolvedValueOnce({ data: { count: 1 }, event_id: "extension.updated:mine" });
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "shared-key" });
    await action.result;
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter",
      version: 1, data: { count: 5 }, actor: { type: "user", id: "another-actor" }, idempotency_key: "shared-key",
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5 });
  });

  it("distinguishes same-key events by the committed event id", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockResolvedValueOnce({ data: { count: 1 }, event_id: "extension.updated:mine" });
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "shared-key" });
    await action.result;
    const event = (id: string, count: number) => {
      applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
        id, data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count }, idempotency_key: "shared-key" },
      }));
    };
    event("extension.updated:mine", 999);
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 1 });
    event("extension.updated:other", 5);
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5 });
  });

  it("marks same-key events for recovery when a malformed reply omits the required event id", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockResolvedValueOnce({ data: { count: 1 } } as unknown as ExtensionActionResult);
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "shared-key" });
    await action.result;
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter",
      version: 1, data: { count: 5 }, idempotency_key: "shared-key",
    }));
    expect(store.recovery("c")).toBe("gap");
  });

  it.each(["", "x".repeat(513)])("does not trust an invalid committed event id", async (eventId) => {
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockResolvedValueOnce({ data: { count: 1 }, event_id: eventId });
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "mine" });
    await action.result;
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:mine", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 999 }, idempotency_key: "mine" },
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 1 });
    expect(store.recovery("c")).toBe("gap");
  });

  it("applies same-key events after an unchanged action with no event", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockResolvedValueOnce({ data: { count: 1 }, event_id: null });
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "noop", idempotencyKey: "shared-key" });
    await action.result;
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:other", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 5 }, idempotency_key: "shared-key" },
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5 });
  });

  it("keeps the action's original space when options change before its response", async () => {
    let resolveAction!: (value: { data: { count: number }; event_id: string }) => void;
    const response = new Promise<{ data: { count: number }; event_id: string }>((resolve) => { resolveAction = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const store = seed();
    const options = { actionId: "increment", idempotencyKey: "mine", space: "original" };
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", options);
    await Promise.resolve();
    options.space = "changed";
    resolveAction({ data: { count: 1 }, event_id: "extension.updated:mine" });
    await action.result;
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:mine", chatomspace: "original", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 999 }, idempotency_key: "mine" },
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 1 });
    expect(store.recovery("c")).toBe("current");
  });

  it("does not apply an old own echo after its exact event id is evicted", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    let sequence = 0;
    vi.spyOn(client.nodes, "action").mockImplementation(() => {
      const index = sequence++;
      return Promise.resolve({ data: { count: index }, event_id: `extension.updated:${String(index)}` });
    });
    const store = seed();
    for (let index = 0; index <= 256; index += 1) {
      await dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: `key-${String(index)}` }).result;
    }
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:0", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 999 }, idempotency_key: "key-0" },
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 256 });
    expect(store.recovery("c")).toBe("gap");
  });

  it("does not apply a late own echo when its action response was lost and its key was evicted", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    let sequence = 0;
    vi.spyOn(client.nodes, "action").mockImplementation(() => {
      const index = sequence++;
      return index === 0
        ? Promise.reject(new Error("offline"))
        : Promise.resolve({ data: { count: index, privateChoice: "mine" }, event_id: `extension.updated:${String(index)}` });
    });
    const store = seed();
    await expect(dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "lost" }).result).rejects.toThrow("offline");
    for (let index = 1; index <= 256; index += 1) {
      await dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: `key-${String(index)}` }).result;
    }
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:lost", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 1 }, idempotency_key: "lost" },
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 256, privateChoice: "mine" });
    expect(store.recovery("c")).toBe("gap");
  });

  it("continues applying unrelated events after many event ids have been evicted", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    let sequence = 0;
    vi.spyOn(client.nodes, "action").mockImplementation(() => {
      const index = sequence++;
      return Promise.resolve({ data: { count: index }, event_id: `extension.updated:mine-${String(index)}` });
    });
    const store = seed();
    for (let index = 0; index < 1000; index += 1) {
      await dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: `key-${String(index)}` }).result;
    }
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:foreign-62", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 1234 }, idempotency_key: "never-used-by-us" },
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 1234 });
    expect(store.recovery("c")).toBe("current");
    for (const index of [0, 1, 100, 743]) {
      applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
        id: `extension.updated:mine-${String(index)}`, data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: index }, idempotency_key: `key-${String(index)}` },
      }));
      expect(extOf(store, "ext-1")?.data).toEqual({ count: 1234 });
    }
    expect(store.recovery("c")).toBe("gap");
  });

  it("marks recovery if a replaced event id arrives after the same key is reused", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action")
      .mockResolvedValueOnce({ data: { count: 1 }, event_id: "extension.updated:old" })
      .mockResolvedValueOnce({ data: { count: 2 }, event_id: "extension.updated:new" });
    const store = seed();
    const options = { actionId: "increment", idempotencyKey: "shared" };
    await dispatchExtensionAction(client, store, "c", "m-1", "ext-1", options).result;
    await dispatchExtensionAction(client, store, "c", "m-1", "ext-1", options).result;
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:old", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 999 }, idempotency_key: "shared" },
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 2 });
    expect(store.recovery("c")).toBe("gap");
  });

  it("does not discard an update for another instance that shares our key", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockResolvedValueOnce({ data: { count: 1 }, event_id: null });
    const store = seed([counterExtension(0), { ...counterExtension(0), instanceId: "ext-2" }]);
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "shared-key" });
    await action.result;
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m-1", channel_id: "c", instance_id: "ext-2", type: "test.counter",
      version: 1, data: { count: 5 }, actor: { type: "user", id: "42" }, idempotency_key: "shared-key",
    }));
    expect(extOf(store, "ext-2")?.data).toEqual({ count: 5 });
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
  it("holds a possible own echo until the action reveals its event id", async () => {
    let resolveAction!: (value: { data: { count: number }; event_id: string }) => void;
    const response = new Promise<{ data: { count: number }; event_id: string }>((resolve) => { resolveAction = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const replay = vi.spyOn(client.nodes, "replay");
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "mine", optimistic: () => ({ count: 1 }) });
    await Promise.resolve();
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:mine", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 999 }, idempotency_key: "mine" },
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 1 });
    resolveAction({ data: { count: 1 }, event_id: "extension.updated:mine" });
    await expect(action.result).resolves.toEqual({ count: 1 });
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 1 });
    expect(replay).not.toHaveBeenCalled();
    expect(store.recovery("c")).toBe("current");
  });

  it("replays a foreign same-key event that arrived before the action response", async () => {
    let resolveAction!: (value: { data: { count: number }; event_id: string }) => void;
    const response = new Promise<{ data: { count: number }; event_id: string }>((resolve) => { resolveAction = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const replay = vi.spyOn(client.nodes, "replay").mockResolvedValueOnce({ data: { count: 5 }, event_id: "extension.updated:mine" });
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "shared" });
    await Promise.resolve();
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:other", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 5 }, idempotency_key: "shared" },
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 0 });
    resolveAction({ data: { count: 1 }, event_id: "extension.updated:mine" });
    await expect(action.result).resolves.toEqual({ count: 5 });
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5 });
    expect(replay).toHaveBeenCalledTimes(1);
  });

  it("marks recovery rather than applying a stale response when pending event ids overflow", async () => {
    let resolveAction!: (value: { data: { count: number }; event_id: string }) => void;
    const response = new Promise<{ data: { count: number }; event_id: string }>((resolve) => { resolveAction = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const replay = vi.spyOn(client.nodes, "replay");
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "shared" });
    await Promise.resolve();
    for (let index = 0; index < 65; index += 1) {
      applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
        id: `extension.updated:other-${String(index)}`, data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: index }, idempotency_key: "shared" },
      }));
    }
    resolveAction({ data: { count: 1 }, event_id: "extension.updated:mine" });
    await action.result;
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 0 });
    expect(store.recovery("c")).toBe("gap");
    expect(replay).not.toHaveBeenCalled();
  });

  it("marks recovery when an action fails after an ambiguous event", async () => {
    let rejectAction!: (error: Error) => void;
    const response = new Promise<{ data: { count: number }; event_id: null }>((_resolve, reject) => { rejectAction = reject; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "shared" });
    const rejected = expect(action.result).rejects.toThrow("offline");
    await Promise.resolve();
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:other", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 5 }, idempotency_key: "shared" },
    }));
    rejectAction(new Error("offline"));
    await rejected;
    expect(store.recovery("c")).toBe("gap");
  });

  it("starts recovery for a subscribed channel when action completion detects a gap", async () => {
    const { ChatomChat } = await import("../chat.js");
    const { FakeTransport, channelName } = await import("../transport.js");
    let resolveAction!: (value: { data: { count: number }, event_id: null }) => void;
    const response = new Promise<{ data: { count: number }; event_id: null }>((resolve) => { resolveAction = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const recovery = vi.spyOn(client.channels, "recover").mockRejectedValue(new Error("offline"));
    const store = seed();
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, store, transport });
    chat.ensureChannelSubscription("c");
    const action = chat.channel("c").extensionAction("m-1", "ext-1", { actionId: "vote", idempotencyKey: "shared" });
    await Promise.resolve();
    transport.emit(channelName("c"), "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:other", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 5 }, idempotency_key: "shared" },
    }));
    expect(store.recovery("c")).toBe("current");
    resolveAction({ data: { count: 1 }, event_id: null });
    await action.result;
    await vi.waitFor(() => { expect(recovery).toHaveBeenCalledTimes(1); });
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(recovery).toHaveBeenCalledTimes(1);
    expect(store.recovery("c")).toBe("gap");
    chat.disconnect();
  });

  it("does not start action recovery after the channel disconnects", async () => {
    const { ChatomChat } = await import("../chat.js");
    const { FakeTransport, channelName } = await import("../transport.js");
    let resolveAction!: (value: { data: { count: number }, event_id: null }) => void;
    const response = new Promise<{ data: { count: number }; event_id: null }>((resolve) => { resolveAction = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const recovery = vi.spyOn(client.channels, "recover");
    const store = seed();
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, store, transport });
    chat.ensureChannelSubscription("c");
    const action = chat.channel("c").extensionAction("m-1", "ext-1", { actionId: "vote", idempotencyKey: "shared" });
    await Promise.resolve();
    transport.emit(channelName("c"), "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:other", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 5 }, idempotency_key: "shared" },
    }));
    chat.disconnect();
    resolveAction({ data: { count: 1 }, event_id: null });
    await action.result;
    expect(store.recovery("c")).toBe("gap");
    expect(recovery).not.toHaveBeenCalled();
  });

  it("marks recovery after a denied action rather than guessing who sent a prior echo", async () => {
    let rejectAction!: (error: Error) => void;
    const response = new Promise<{ data: { count: number }; event_id: null }>((_resolve, reject) => { rejectAction = reject; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "shared" });
    const rejected = expect(action.result).rejects.toMatchObject({ status: 403 });
    await Promise.resolve();
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:unknown", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 5 }, actor: { type: "user", id: "another-actor" }, idempotency_key: "shared" },
    }));
    rejectAction(new ChatomApiError({ status: 403, error: "action_not_allowed", message: "denied", body: {} }));
    await rejected;
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 0 });
    expect(store.recovery("c")).toBe("gap");
  });

  it("refuses a replay projection with a different committed event id", async () => {
    let resolveAction!: (value: { data: { count: number }; event_id: string }) => void;
    const response = new Promise<{ data: { count: number }; event_id: string }>((resolve) => { resolveAction = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    vi.spyOn(client.nodes, "replay").mockResolvedValueOnce({ data: { count: 999 }, event_id: "extension.updated:wrong" });
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "shared" });
    await Promise.resolve();
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:other", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 5 }, idempotency_key: "shared" },
    }));
    resolveAction({ data: { count: 1 }, event_id: "extension.updated:mine" });
    await action.result;
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 0 });
    expect(store.recovery("c")).toBe("gap");
  });

  it("does not apply a pending replay projection after the actor changes", async () => {
    const { ChatomChat } = await import("../chat.js");
    let resolveAction!: (value: { data: { privateChoice: string }, event_id: null }) => void;
    let resolveReplay!: (value: { data: { privateChoice: string }, event_id: null }) => void;
    const response = new Promise<{ data: { privateChoice: string }; event_id: null }>((resolve) => { resolveAction = resolve; });
    const replayResponse = new Promise<{ data: { privateChoice: string }; event_id: null }>((resolve) => { resolveReplay = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const replay = vi.spyOn(client.nodes, "replay").mockReturnValueOnce(replayResponse);
    const store = seed();
    const chat = new ChatomChat({ client, store, userId: "actor-a" });
    const action = chat.channel("c").extensionAction("m-1", "ext-1", { actionId: "vote", idempotencyKey: "mine" });
    await Promise.resolve();
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter",
      version: 1, data: { count: 5 }, idempotency_key: "other",
    }));
    resolveAction({ data: { privateChoice: "actor-a" }, event_id: null });
    await vi.waitFor(() => { expect(replay).toHaveBeenCalledTimes(1); });
    chat.setUser("actor-b");
    expect(replay.mock.calls[0]?.[3]?.signal?.aborted).toBe(true);
    resolveReplay({ data: { privateChoice: "actor-a" }, event_id: null });
    await action.result.catch(() => undefined);
    expect(extOf(store, "ext-1")?.data).not.toEqual({ privateChoice: "actor-a" });
  });

  it("does not send old queued actions or block a new actor when the actor changes twice", async () => {
    const { ChatomChat } = await import("../chat.js");
    let resolveOld!: (value: { data: { count: number }, event_id: null }) => void;
    const oldResponse = new Promise<{ data: { count: number }, event_id: null }>((resolve) => { resolveOld = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    const writes = vi.spyOn(client.nodes, "action").mockReturnValueOnce(oldResponse).mockResolvedValueOnce({ data: { count: 7 }, event_id: null });
    const store = seed();
    const chat = new ChatomChat({ client, store, userId: "actor-a" });
    const channel = chat.channel("c");
    const first = channel.extensionAction("m-1", "ext-1", { actionId: "first", idempotencyKey: "old-1" });
    const queued = channel.extensionAction("m-1", "ext-1", { actionId: "queued", idempotencyKey: "old-2" });
    const firstRejected = expect(first.result).rejects.toThrow("actor changed");
    const queuedRejected = expect(queued.result).rejects.toThrow("actor changed");
    await Promise.resolve();
    chat.setUser("actor-b");
    expect(store.isOwnExtensionAction("old-1")).toBe(false);
    // The reset is a module-private hook, not part of the public ChatomStore surface.
    expect("clearExtensionActionEchoes" in store).toBe(false);
    const current = channel.extensionAction("m-1", "ext-1", { actionId: "current", idempotencyKey: "new" });
    await expect(current.result).resolves.toEqual({ count: 7 });
    chat.setUser("actor-a");
    resolveOld({ data: { count: 99 }, event_id: null });
    await Promise.all([firstRejected, queuedRejected]);
    expect(writes.mock.calls.map((call) => call[2].actionId)).toEqual(["first", "current"]);
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 7 });
  });

  it("marks recovery for an old echo after switching from actor A to B and back", async () => {
    const { ChatomChat } = await import("../chat.js");
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(new Promise(() => undefined));
    const store = seed();
    const chat = new ChatomChat({ client, store, userId: "actor-a" });
    const action = chat.channel("c").extensionAction("m-1", "ext-1", { actionId: "vote", idempotencyKey: "old-key" });
    const rejected = expect(action.result).rejects.toThrow("actor changed");
    await Promise.resolve();
    chat.setUser("actor-b");
    await rejected;
    chat.setUser("actor-a");
    store.applyExtensionUpdated({ channelId: "c", messageId: "m-1", instanceId: "ext-1", version: 1, data: { count: 5, privateChoice: "mine" } });
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:old", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 1 }, idempotency_key: "old-key" },
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5, privateChoice: "mine" });
    expect(store.recovery("c")).toBe("gap");
  });

  it("retains completed event uncertainty after changing actors", async () => {
    const { ChatomChat } = await import("../chat.js");
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockResolvedValueOnce({ data: { count: 5, privateChoice: "mine" }, event_id: "extension.updated:old" });
    const store = seed();
    const chat = new ChatomChat({ client, store, userId: "actor-a" });
    await chat.channel("c").extensionAction("m-1", "ext-1", { actionId: "vote", idempotencyKey: "old-key" }).result;
    chat.setUser("actor-b");
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:old", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 1 }, idempotency_key: "old-key" },
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5, privateChoice: "mine" });
    expect(store.recovery("c")).toBe("gap");
  });

  it("retains uncertainty for a queued duplicate after the first same-key action settles", async () => {
    const { ChatomChat } = await import("../chat.js");
    const client = new ChatomClient({ baseUrl: BASE });
    const writes = vi.spyOn(client.nodes, "action")
      .mockResolvedValueOnce({ data: { count: 5 }, event_id: "extension.updated:first" })
      .mockReturnValueOnce(new Promise(() => undefined));
    const store = seed();
    const chat = new ChatomChat({ client, store, userId: "actor-a" });
    const channel = chat.channel("c");
    const options = { actionId: "vote", idempotencyKey: "shared" };
    const first = channel.extensionAction("m-1", "ext-1", options);
    const second = channel.extensionAction("m-1", "ext-1", options);
    const rejected = expect(second.result).rejects.toThrow("actor changed");
    await first.result;
    await vi.waitFor(() => { expect(writes).toHaveBeenCalledTimes(2); });
    chat.setUser("actor-b");
    await rejected;
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:unknown", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 999 }, idempotency_key: "shared" },
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5 });
    expect(store.recovery("c")).toBe("gap");
  });

  it("rejects old pending actions even if their first HTTP request never finishes", async () => {
    const { ChatomChat } = await import("../chat.js");
    const client = new ChatomClient({ baseUrl: BASE });
    const writes = vi.spyOn(client.nodes, "action").mockReturnValueOnce(new Promise(() => undefined));
    const chat = new ChatomChat({ client, store: seed(), userId: "actor-a" });
    const channel = chat.channel("c");
    const first = channel.extensionAction("m-1", "ext-1", { actionId: "first" });
    const queued = channel.extensionAction("m-1", "ext-1", { actionId: "queued" });
    const settled = Promise.allSettled([first.result, queued.result]);
    await Promise.resolve();
    chat.setUser("actor-b");
    const outcome = await Promise.race([settled, new Promise<"waiting">((resolve) => setTimeout(() => { resolve("waiting"); }, 30))]);
    expect(outcome).not.toBe("waiting");
    expect(outcome).toMatchObject([{ status: "rejected" }, { status: "rejected" }]);
    expect(writes).toHaveBeenCalledTimes(1);
  });

  it("aborts the in-flight action request when the actor changes", async () => {
    const { ChatomChat } = await import("../chat.js");
    const client = new ChatomClient({ baseUrl: BASE });
    const writes = vi.spyOn(client.nodes, "action").mockReturnValueOnce(new Promise(() => undefined));
    const chat = new ChatomChat({ client, store: seed(), userId: "actor-a" });
    const action = chat.channel("c").extensionAction("m-1", "ext-1", { actionId: "vote" });
    const rejected = expect(action.result).rejects.toThrow("actor changed");
    await Promise.resolve();
    const signal = writes.mock.calls[0]?.[3]?.signal;
    expect(signal?.aborted).toBe(false);
    chat.setUser("actor-b");
    expect(signal?.aborted).toBe(true);
    await rejected;
  });

  it("passes actor-change cancellation to the HTTP transport", async () => {
    const { ChatomChat } = await import("../chat.js");
    let aborted = false;
    const fetch = vi.fn((_url: string, init?: RequestInit) => new Promise<Response>((_resolve, reject) => {
      init?.signal?.addEventListener("abort", () => { aborted = true; reject(new Error("aborted")); }, { once: true });
    }));
    const client = new ChatomClient({ baseUrl: BASE, fetch });
    const chat = new ChatomChat({ client, store: seed(), userId: "actor-a" });
    const action = chat.channel("c").extensionAction("m-1", "ext-1", { actionId: "vote" });
    const rejected = expect(action.result).rejects.toThrow("actor changed");
    await vi.waitFor(() => { expect(fetch).toHaveBeenCalledTimes(1); });
    chat.setUser("actor-b");
    expect(aborted).toBe(true);
    await rejected;
  });

  it("does not send an action when its value changes the actor during JSON serialization", async () => {
    const { ChatomChat } = await import("../chat.js");
    const client = new ChatomClient({ baseUrl: BASE });
    const writes = vi.spyOn(client.nodes, "action").mockResolvedValue({ data: { count: 1 }, event_id: null });
    const chat = new ChatomChat({ client, store: seed(), userId: "actor-a" });
    const value = { toJSON: () => { chat.setUser("actor-b"); return "choice"; } };
    const action = chat.channel("c").extensionAction("m-1", "ext-1", { actionId: "vote", value });
    await expect(action.result).rejects.toThrow("actor changed");
    expect(writes).not.toHaveBeenCalled();
  });

  it("does not send or apply an action when its optimistic reducer changes the actor", async () => {
    const { ChatomChat } = await import("../chat.js");
    const client = new ChatomClient({ baseUrl: BASE });
    const writes = vi.spyOn(client.nodes, "action").mockResolvedValue({ data: { count: 1 }, event_id: null });
    const store = seed();
    const chat = new ChatomChat({ client, store, userId: "actor-a" });
    const action = chat.channel("c").extensionAction("m-1", "ext-1", {
      actionId: "vote",
      optimistic: () => { chat.setUser("actor-b"); return { count: 99 }; },
    });
    await expect(action.result).rejects.toThrow("actor changed");
    expect(writes).not.toHaveBeenCalled();
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 0 });
  });

  it("does not send an action when its key generator changes the actor", async () => {
    const { ChatomChat } = await import("../chat.js");
    const client = new ChatomClient({ baseUrl: BASE });
    const writes = vi.spyOn(client.nodes, "action").mockResolvedValue({ data: { count: 1 }, event_id: null });
    const chat = new ChatomChat({ client, store: seed(), userId: "actor-a" });
    const action = chat.channel("c").extensionAction("m-1", "ext-1", {
      actionId: "vote", generateId: () => { chat.setUser("actor-b"); return "key"; },
    });
    await expect(action.result).rejects.toThrow("actor changed");
    expect(writes).not.toHaveBeenCalled();
  });

  it("does not send an action when reading its options changes the actor", async () => {
    const { ChatomChat } = await import("../chat.js");
    const client = new ChatomClient({ baseUrl: BASE });
    const writes = vi.spyOn(client.nodes, "action").mockResolvedValue({ data: { count: 1 }, event_id: null });
    const chat = new ChatomChat({ client, store: seed(), userId: "actor-a" });
    const options = { get actionId() { chat.setUser("actor-b"); return "vote"; }, idempotencyKey: "key" };
    const action = chat.channel("c").extensionAction("m-1", "ext-1", options);
    await expect(action.result).rejects.toThrow("actor changed");
    expect(writes).not.toHaveBeenCalled();
  });

  it("does not apply a queued optimistic rebase after its reducer changes the actor", async () => {
    const { ChatomChat } = await import("../chat.js");
    let resolveFirst!: (value: { data: { count: number }; event_id: null }) => void;
    const client = new ChatomClient({ baseUrl: BASE });
    const writes = vi.spyOn(client.nodes, "action").mockReturnValue(new Promise((resolve) => { resolveFirst = resolve; }));
    const store = seed();
    const chat = new ChatomChat({ client, store, userId: "actor-a" });
    const channel = chat.channel("c");
    const first = channel.extensionAction("m-1", "ext-1", { actionId: "first" });
    let calls = 0;
    let dataAtSwitch: unknown;
    const second = channel.extensionAction("m-1", "ext-1", {
      actionId: "second",
      optimistic: () => {
        if (++calls === 2) {
          chat.setUser("actor-b");
          dataAtSwitch = extOf(store, "ext-1")?.data;
        }
        return { count: calls === 1 ? 99 : 55 };
      },
    });
    const settled = Promise.allSettled([first.result, second.result]);
    await Promise.resolve();
    resolveFirst({ data: { count: 1 }, event_id: null });
    expect((await settled).map((result) => result.status)).toEqual(["rejected", "rejected"]);
    await Promise.resolve();
    expect(extOf(store, "ext-1")?.data).toEqual(dataAtSwitch);
    expect(writes).toHaveBeenCalledTimes(1);
  });

  it.each([false, true])("does not send an action queued by an abort listener during actor transition (nested=%s)", async (nested) => {
    const { ChatomChat } = await import("../chat.js");
    const client = new ChatomClient({ baseUrl: BASE });
    const chat = new ChatomChat({ client, store: seed(), userId: "actor-a" });
    const channel = chat.channel("c");
    let reentrant: ReturnType<typeof dispatchExtensionAction> | undefined;
    const writes = vi.spyOn(client.nodes, "action").mockImplementation((_message, _instance, input, options) => {
      if (input.actionId === "original") {
        options?.signal?.addEventListener("abort", () => {
          if (nested) chat.setUser("actor-c");
          reentrant = channel.extensionAction("m-1", "ext-1", { actionId: "reentrant" });
          void reentrant.result.catch(() => undefined);
        }, { once: true });
        return new Promise(() => undefined);
      }
      return Promise.resolve({ data: { count: 9 }, event_id: null });
    });
    const original = channel.extensionAction("m-1", "ext-1", { actionId: "original" });
    const rejected = expect(original.result).rejects.toThrow("actor changed");
    await Promise.resolve();
    chat.setUser("actor-b");
    await rejected;
    await Promise.resolve();
    expect(reentrant).toBeDefined();
    await expect(reentrant?.result).rejects.toThrow("actor changed");
    expect(writes.mock.calls.map((call) => call[2].actionId)).toEqual(["original"]);
  });

  it("marks a possible old echo received synchronously during actor cancellation", async () => {
    const { ChatomChat } = await import("../chat.js");
    const client = new ChatomClient({ baseUrl: BASE });
    const store = seed();
    vi.spyOn(client.nodes, "action").mockImplementation((_message, _instance, _input, options) => {
      options?.signal?.addEventListener("abort", () => {
        applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
          id: "extension.updated:old", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 999 }, idempotency_key: "old" },
        }));
      }, { once: true });
      return new Promise(() => undefined);
    });
    const chat = new ChatomChat({ client, store, userId: "actor-a" });
    const action = chat.channel("c").extensionAction("m-1", "ext-1", { actionId: "vote", idempotencyKey: "old" });
    const rejected = expect(action.result).rejects.toThrow("actor changed");
    await Promise.resolve();
    chat.setUser("actor-b");
    await rejected;
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 0 });
    expect(store.recovery("c")).toBe("gap");
  });

  it("rejects an old result if a store subscriber changes the actor during reconciliation", async () => {
    const { ChatomChat } = await import("../chat.js");
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockResolvedValueOnce({ data: { privateChoice: "actor-a" }, event_id: null });
    const store = seed();
    const chat = new ChatomChat({ client, store, userId: "actor-a" });
    const unsubscribe = store.state.subscribe(() => { chat.setUser("actor-b"); });
    const action = chat.channel("c").extensionAction("m-1", "ext-1", { actionId: "vote" });
    await expect(action.result).rejects.toThrow("actor changed");
    unsubscribe();
  });

  it("rejects with actor change if a subscriber switches actor during rollback", async () => {
    const { ChatomChat } = await import("../chat.js");
    let fail!: (reason: Error) => void;
    const response = new Promise<{ data: { count: number }; event_id: null }>((_resolve, reject) => { fail = reject; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const store = seed();
    const chat = new ChatomChat({ client, store, userId: "actor-a" });
    const action = chat.channel("c").extensionAction("m-1", "ext-1", { actionId: "vote", optimistic: () => ({ count: 1 }) });
    const rejected = expect(action.result).rejects.toThrow("actor changed");
    const unsubscribe = store.state.subscribe(() => { chat.setUser("actor-b"); });
    await Promise.resolve();
    fail(new Error("offline"));
    await rejected;
    unsubscribe();
  });

  it("does not mark the new actor's store for recovery when an old replay fails", async () => {
    const { ChatomChat } = await import("../chat.js");
    let resolveAction!: (value: { data: { count: number }, event_id: null }) => void;
    let rejectReplay!: (reason: Error) => void;
    const response = new Promise<{ data: { count: number }; event_id: null }>((resolve) => { resolveAction = resolve; });
    const replayResponse = new Promise<{ data: { count: number }; event_id: null }>((_resolve, reject) => { rejectReplay = reject; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const replay = vi.spyOn(client.nodes, "replay").mockReturnValueOnce(replayResponse);
    const store = seed();
    const chat = new ChatomChat({ client, store, userId: "actor-a" });
    const action = chat.channel("c").extensionAction("m-1", "ext-1", { actionId: "vote", idempotencyKey: "mine" });
    const rejected = expect(action.result).rejects.toThrow("actor changed");
    await Promise.resolve();
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter",
      version: 1, data: { count: 5 }, idempotency_key: "other",
    }));
    resolveAction({ data: { count: 1 }, event_id: null });
    await vi.waitFor(() => { expect(replay).toHaveBeenCalledTimes(1); });
    chat.setUser("actor-b");
    rejectReplay(new Error("offline"));
    await rejected;
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5 });
    expect(store.recovery("c")).toBe("current");
  });

  it.each([1, 2])("uses an actor projection from receipt-only replay after an overlapping event (current %i)", async (current) => {
    let resolveAction!: (value: { data: { count: number; privateChoice: string }, event_id: null }) => void;
    const response = new Promise<{ data: { count: number; privateChoice: string }; event_id: null }>((resolve) => { resolveAction = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    const actionApi = vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const replay = vi.spyOn(client.nodes, "replay").mockResolvedValueOnce({ data: { count: current, privateChoice: "mine" }, event_id: null });
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", idempotencyKey: "mine", space: "example" });
    await Promise.resolve();
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter",
      version: 1, data: { count: 2 }, idempotency_key: "other",
    }));
    resolveAction({ data: { count: 1, privateChoice: "mine" }, event_id: null });
    await expect(action.result).resolves.toEqual({ count: current, privateChoice: "mine" });
    expect(extOf(store, "ext-1")?.data).toEqual({ count: current, privateChoice: "mine" });
    expect(actionApi).toHaveBeenCalledTimes(1);
    expect(replay.mock.calls[0]?.[2]).toEqual({ actionId: "increment", value: undefined, idempotencyKey: "mine" });
    expect(replay.mock.calls[0]?.[3]?.space).toBe("example");
  });

  it("keeps a later event visible and marks recovery if receipt-only replay fails", async () => {
    let resolveAction!: (value: { data: { count: number }, event_id: null }) => void;
    const response = new Promise<{ data: { count: number }; event_id: null }>((resolve) => { resolveAction = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    const actionApi = vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    vi.spyOn(client.nodes, "replay").mockRejectedValueOnce(new Error("unavailable"));
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment" });
    await Promise.resolve();
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter",
      version: 1, data: { count: 2 }, idempotency_key: "other",
    }));
    resolveAction({ data: { count: 1 }, event_id: null });
    await expect(action.result).resolves.toEqual({ count: 1 });
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 2 });
    expect(store.recovery("c")).toBe("gap");
    expect(actionApi).toHaveBeenCalledTimes(1);
  });

  it("replays the JSON value sent before the caller mutates its object", async () => {
    let resolveAction!: (value: { data: { count: number }, event_id: null }) => void;
    const response = new Promise<{ data: { count: number }; event_id: null }>((resolve) => { resolveAction = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    const write = vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const replay = vi.spyOn(client.nodes, "replay").mockResolvedValueOnce({ data: { count: 2 }, event_id: null });
    const store = seed();
    const value = { choices: ["a"] };
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "vote", value, idempotencyKey: "mine" });
    await Promise.resolve();
    value.choices.push("b");
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter",
      version: 1, data: { count: 2 }, idempotency_key: "other",
    }));
    resolveAction({ data: { count: 1 }, event_id: null });
    await action.result;
    expect(write.mock.calls[0]?.[2].value).toEqual({ choices: ["a"] });
    expect(replay.mock.calls[0]?.[2].value).toEqual({ choices: ["a"] });
  });

  it("replays when a message snapshot replaces the node during the action", async () => {
    let resolveAction!: (value: { data: { count: number }, event_id: null }) => void;
    const response = new Promise<{ data: { count: number }; event_id: null }>((resolve) => { resolveAction = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const replay = vi.spyOn(client.nodes, "replay").mockResolvedValueOnce({ data: { count: 5 }, event_id: null });
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", optimistic: (cur) => ({ count: Number(cur.count) + 1 }) });
    await Promise.resolve();
    store.upsertMessage(serverMessage({ id: "m-1", nodes: [counterExtension(5)] }));
    resolveAction({ data: { count: 1 }, event_id: null });
    await expect(action.result).resolves.toEqual({ count: 5 });
    expect(replay).toHaveBeenCalledTimes(1);
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5 });
  });

  it("retains a message snapshot when the pending action fails", async () => {
    let rejectAction!: (reason: Error) => void;
    const response = new Promise<{ data: { count: number }; event_id: null }>((_resolve, reject) => { rejectAction = reject; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(response);
    const replay = vi.spyOn(client.nodes, "replay");
    const store = seed();
    const action = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment", optimistic: (cur) => ({ count: Number(cur.count) + 1 }) });
    await Promise.resolve();
    store.upsertMessage(serverMessage({ id: "m-1", nodes: [counterExtension(5)] }));
    const rejected = expect(action.result).rejects.toThrow("failed");
    rejectAction(new Error("failed"));
    await rejected;
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5 });
    expect(replay).not.toHaveBeenCalled();
  });

  it("rebases a later optimistic action on a snapshot before both actions fail", async () => {
    let rejectFirst!: (error: Error) => void;
    let rejectSecond!: (error: Error) => void;
    const firstResponse = new Promise<{ data: { count: number }, event_id: null }>((_resolve, reject) => { rejectFirst = reject; });
    const secondResponse = new Promise<{ data: { count: number }; event_id: null }>((_resolve, reject) => { rejectSecond = reject; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(firstResponse).mockReturnValueOnce(secondResponse);
    const store = seed();
    const increment = { actionId: "increment", optimistic: (cur: Record<string, unknown>) => ({ count: Number(cur.count) + 1 }) };
    const first = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", increment);
    await Promise.resolve();
    store.upsertMessage(serverMessage({ id: "m-1", nodes: [counterExtension(5)] }));
    const second = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", increment);
    const firstRejected = expect(first.result).rejects.toThrow("first");
    rejectFirst(new Error("first"));
    await firstRejected;
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 6 });
    const secondRejected = expect(second.result).rejects.toThrow("second");
    rejectSecond(new Error("second"));
    await secondRejected;
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5 });
  });

  it("retries a crossed replay before releasing a later queued action", async () => {
    let resolveFirst!: (value: { data: { count: number }, event_id: null }) => void;
    let resolveReplay!: (value: { data: { count: number }, event_id: null }) => void;
    let resolveSecond!: (value: { data: { count: number }, event_id: null }) => void;
    const firstResponse = new Promise<{ data: { count: number }, event_id: null }>((resolve) => { resolveFirst = resolve; });
    const replayResponse = new Promise<{ data: { count: number }, event_id: null }>((resolve) => { resolveReplay = resolve; });
    const secondResponse = new Promise<{ data: { count: number }; event_id: null }>((resolve) => { resolveSecond = resolve; });
    const client = new ChatomClient({ baseUrl: BASE });
    const writes = vi.spyOn(client.nodes, "action").mockReturnValueOnce(firstResponse).mockReturnValueOnce(secondResponse);
    const replay = vi.spyOn(client.nodes, "replay").mockReturnValueOnce(replayResponse).mockResolvedValueOnce({ data: { count: 5 }, event_id: null });
    const store = seed();
    const increment = { actionId: "increment", optimistic: (cur: Record<string, unknown>) => ({ count: Number(cur.count) + 1 }) };
    const first = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", increment);
    await Promise.resolve();
    const event = (count: number) => { applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter",
      version: 1, data: { count }, idempotency_key: `other-${String(count)}`,
    })); };
    event(2);
    resolveFirst({ data: { count: 1 }, event_id: null });
    await vi.waitFor(() => { expect(replay).toHaveBeenCalledTimes(1); });
    const second = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", increment);
    event(5);
    resolveReplay({ data: { count: 2 }, event_id: null });
    await first.result;
    expect(replay).toHaveBeenCalledTimes(2);
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 6 });
    resolveSecond({ data: { count: 6 }, event_id: null });
    await second.result;
    expect(writes).toHaveBeenCalledTimes(2);
  });

  it("bounds a stuck replay and releases the action queue", async () => {
    vi.useFakeTimers();
    try {
      let resolveFirst!: (value: { data: { count: number }, event_id: null }) => void;
      const response = new Promise<{ data: { count: number }, event_id: null }>((resolve) => { resolveFirst = resolve; });
      const client = new ChatomClient({ baseUrl: BASE });
      vi.spyOn(client.nodes, "action").mockReturnValueOnce(response).mockResolvedValueOnce({ data: { count: 3 }, event_id: null });
      vi.spyOn(client.nodes, "replay").mockReturnValueOnce(new Promise(() => { /* Never settles. */ }));
      const store = seed();
      const first = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment" });
      await Promise.resolve();
      applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
        message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter",
        version: 1, data: { count: 2 }, idempotency_key: "other",
      }));
      resolveFirst({ data: { count: 1 }, event_id: null });
      await Promise.resolve();
      await vi.advanceTimersByTimeAsync(5000);
      await expect(first.result).resolves.toEqual({ count: 1 });
      expect(store.recovery("c")).toBe("gap");
      const second = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment" });
      await expect(second.result).resolves.toEqual({ count: 3 });
    } finally {
      vi.useRealTimers();
    }
  });

  it("rebases pending actions on another actor's update and retains it after a failure", async () => {
    let rejectFirst!: (reason: Error) => void;
    let rejectSecond!: (reason: Error) => void;
    const firstResponse = new Promise<{ data: { count: number }, event_id: null }>((_resolve, reject) => { rejectFirst = reject; });
    const secondResponse = new Promise<{ data: { count: number }; event_id: null }>((_resolve, reject) => { rejectSecond = reject; });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(firstResponse).mockReturnValueOnce(secondResponse);
    const store = seed();
    const increment = { actionId: "increment", optimistic: (cur: Record<string, unknown>) => ({ count: Number(cur.count) + 1 }) };
    const first = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", increment);
    const second = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", increment);
    applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter",
      version: 1, data: { count: 5 }, idempotency_key: "another-actor",
    }));
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5 });
    const firstRejected = expect(first.result).rejects.toThrow("first failed");
    rejectFirst(new Error("first failed"));
    await firstRejected;
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 6 });
    const secondRejected = expect(second.result).rejects.toThrow("second failed");
    rejectSecond(new Error("second failed"));
    await secondRejected;
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 5 });
  });

  it.each(["success", "failure"] as const)("orders HTTP writes and preserves later optimism after an earlier %s", async (outcome) => {
    let resolve!: (value: { data: { count: number }, event_id: string }) => void;
    let reject!: (reason: Error) => void;
    const firstResponse = new Promise<{ data: { count: number }, event_id: string }>((yes, no) => { resolve = yes; reject = no; });
    let resolveSecond!: (value: { data: { count: number }, event_id: string }) => void;
    const secondResponse = new Promise<{ data: { count: number }; event_id: string }>((yes) => { resolveSecond = yes; });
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
      resolve({ data: { count: 4 }, event_id: "extension.updated:first" });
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
    resolveSecond({ data: { count: 9 }, event_id: "extension.updated:second" });
    await expect(second.result).resolves.toEqual({ count: 9 });
    expect(action).toHaveBeenCalledTimes(2);
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 9 });
    for (const key of ["first", "second"]) {
      applyEvent(store, "c", "extension.updated", eventEnvelope("extension.updated", {
        id: `extension.updated:${key}`,
        data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: -1 }, idempotency_key: key },
      }));
    }
    expect(extOf(store, "ext-1")?.data).toEqual({ count: 9 });
  });

  it("rolls a failed queued action back to the preceding server result and accepts a later action", async () => {
    let resolveFirst!: (value: { data: { count: number }, event_id: null }) => void;
    let rejectSecond!: (reason: Error) => void;
    const firstResponse = new Promise<{ data: { count: number }, event_id: null }>((resolve) => { resolveFirst = resolve; });
    const secondResponse = new Promise<{ data: { count: number }, event_id: null }>((_resolve, reject) => { rejectSecond = reject; });
    const client = new ChatomClient({ baseUrl: BASE });
    const action = vi.spyOn(client.nodes, "action").mockReturnValueOnce(firstResponse).mockReturnValueOnce(secondResponse).mockResolvedValue({ data: { count: 8 }, event_id: null });
    const store = seed();
    const increment = { actionId: "increment", optimistic: (cur: Record<string, unknown>) => ({ count: Number(cur.count) + 1 }) };
    const first = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", increment);
    const second = dispatchExtensionAction(client, store, "c", "m-1", "ext-1", increment);
    resolveFirst({ data: { count: 6 }, event_id: null });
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
    const action = vi.spyOn(client.nodes, "action").mockResolvedValue({ data: { count: 1 }, event_id: null });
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
    const action = vi.spyOn(client.nodes, "action").mockImplementation((_message, instance) => instance === "ext-1" ? new Promise(() => undefined) : Promise.resolve({ data: { count: 2 }, event_id: null }));
    const store = seed([counterExtension(0), { ...counterExtension(0), instanceId: "ext-2" }]);
    dispatchExtensionAction(client, store, "c", "m-1", "ext-1", { actionId: "increment" });
    const other = dispatchExtensionAction(client, store, "c", "m-1", "ext-2", { actionId: "increment" });
    await expect(other.result).resolves.toEqual({ count: 2 });
    expect(action).toHaveBeenCalledTimes(2);
  });
});
