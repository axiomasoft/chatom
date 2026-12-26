import { eventEnvelope } from "../__tests__/eventEnvelope.js";
import { describe, expect, it, vi } from "vitest";

import { ChatomClient } from "../client.js";
import { ChatomChat, createChatomChat } from "../chat.js";
import { FakeTransport, channelName } from "../transport.js";
import { makeFetch } from "./helpers.js";
import type { Message, RecoverySnapshot } from "../types.js";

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

function textDoc(text: string) {
  return { schemaVersion: 1, type: "doc" as const, content: [{ type: "paragraph", content: [{ type: "text", text }] }] };
}

function page<T>(data: T[], nextCursor: string | null = null) {
  return {
    data,
    links: { first: null, last: null, prev: null, next: nextCursor },
    meta: {
      path: "",
      per_page: 50,
      next_cursor: nextCursor,
      prev_cursor: null,
    },
  };
}

function recovery(
  messages: Message[],
  disposition: "replace" | "clear" = "replace",
): RecoverySnapshot {
  return {
    disposition,
    reason: disposition === "clear" ? "not_member" : null,
    schema: 1,
    checkpoint_verdict: "issued",
    checkpoint: "checkpoint-1",
    replacement: [
      "channel",
      "members",
      "messages",
      "reactions",
      "pins",
      "nodes",
      "viewer",
    ],
    history_continuation: null,
    viewer: { last_read_position: null },
    history_cursor: null,
    channel:
      disposition === "clear"
        ? null
        : {
            locked_at: null,
            title: null,
            id: "c",
            type: "messaging",
            name: null,
            revision: 1,
            frozen: false,
            member_count: 0,
            settings: null,
            extra_data: null,
            last_message_at: null,
            archived_at: null,
            created_at: "2026-01-01T00:00:00Z",
            updated_at: "2026-01-01T00:00:00Z",
          },
    members: [],
    removed_members: [],
    messages: messages.map((m, index) => ({
      nodes: [],
      viewer_state: null,

      id: m.id,
      channel_id: "c",
      sender: m.sender,
      type: m.type,
      status: m.status,
      position: messages.length - index,
      revision: m.revision,
      visible: true,
      deleted: false,
      body: m.body,
      content: m.content ?? null,
      created_at: m.created_at,
      updated_at: m.updated_at,
      edited_at: m.edited_at,
      silent: m.silent,
      reply_to_id: m.reply_to_id,
      parent_id: m.parent_id,
      client_message_id: m.client_message_id,
      extra_data: m.extra_data,
    })),
    reactions: [],
    pins: [],
    nodes: [],
    high_position: messages.length,
    core_only: true,
  };
}

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason: unknown) => void;
  const promise = new Promise<T>((yes, no) => { resolve = yes; reject = no; });
  return { promise, resolve, reject };
}

describe("ChatomChat — asynchronous read lifecycle", () => {
  it("does not apply an action-triggered recovery after the actor changes", async () => {
    const old = deferred<RecoverySnapshot>();
    const fresh = deferred<RecoverySnapshot>();
    const actionResponse = deferred<{ data: { count: number }; event_id: null }>();
    const client = new ChatomClient({ baseUrl: BASE });
    const recover = vi.spyOn(client.channels, "recover").mockReturnValueOnce(old.promise).mockReturnValueOnce(fresh.promise);
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(actionResponse.promise);
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, transport, userId: "actor-a" });
    chat.store.upsertMessage(serverMessage({ id: "m-1", nodes: [{ status: "ok", reason: null, type: "test.counter", version: 1, instanceId: "ext-1", fallbackText: null, data: { count: 0 } }] }));
    chat.ensureChannelSubscription("c");
    const action = chat.channel("c").extensionAction("m-1", "ext-1", { actionId: "increment", idempotencyKey: "shared" });
    await Promise.resolve();
    transport.emit(channelName("c"), "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:other", data: { message_id: "m-1", channel_id: "c", instance_id: "ext-1", type: "test.counter", version: 1, data: { count: 5 }, idempotency_key: "shared" },
    }));
    actionResponse.resolve({ data: { count: 1 }, event_id: null });
    await action.result;
    await vi.waitFor(() => { expect(recover).toHaveBeenCalledTimes(1); });
    chat.setUser("actor-b");
    const freshRequest = chat.recoverChannel("c");
    expect(recover).toHaveBeenCalledTimes(2);
    fresh.resolve(recovery([serverMessage({ id: "fresh" })]));
    await freshRequest;
    old.resolve(recovery([serverMessage({ id: "old" })]));
    await Promise.resolve();
    await Promise.resolve();
    expect(chat.store.messages("c").map((message) => message.id)).toEqual(["fresh"]);
    chat.disconnect();
  });

  it("repeats an in-flight recovery when an action discovers a newer gap", async () => {
    const old = deferred<RecoverySnapshot>();
    const fresh = deferred<RecoverySnapshot>();
    const actionResponse = deferred<{ data: { count: number }; event_id: null }>();
    const client = new ChatomClient({ baseUrl: BASE });
    const recover = vi.spyOn(client.channels, "recover").mockReturnValueOnce(old.promise).mockReturnValueOnce(fresh.promise);
    vi.spyOn(client.nodes, "action").mockReturnValueOnce(actionResponse.promise);
    vi.spyOn(client.nodes, "replay").mockRejectedValueOnce(new Error("unavailable"));
    const chat = new ChatomChat({ client, transport: new FakeTransport(), userId: "actor-a" });
    chat.store.upsertMessage(serverMessage({ id: "m-1", nodes: [{ status: "ok", reason: null, type: "test.counter", version: 1, instanceId: "ext-1", fallbackText: null, data: { count: 0 } }] }));
    chat.ensureChannelSubscription("c");
    const oldRequest = chat.recoverChannel("c");
    const action = chat.channel("c").extensionAction("m-1", "ext-1", { actionId: "increment", idempotencyKey: "mine" });
    await Promise.resolve();
    chat.store.applyExtensionUpdated({ channelId: "c", messageId: "m-1", instanceId: "ext-1", version: 1, data: { count: 5 } });
    actionResponse.resolve({ data: { count: 1 }, event_id: null });
    await action.result;
    expect(recover).toHaveBeenCalledTimes(1);
    old.resolve(recovery([serverMessage({ id: "older" })]));
    await oldRequest;
    await vi.waitFor(() => { expect(recover).toHaveBeenCalledTimes(2); });
    fresh.resolve(recovery([serverMessage({ id: "fresh" })]));
    await vi.waitFor(() => { expect(chat.store.messages("c").map((message) => message.id)).toEqual(["fresh"]); });
    chat.disconnect();
  });

  it("discards a recovery from the previous actor and lets the new actor recover immediately", async () => {
    const old = deferred<RecoverySnapshot>();
    const current = deferred<RecoverySnapshot>();
    const client = new ChatomClient({ baseUrl: BASE });
    const recover = vi.spyOn(client.channels, "recover").mockReturnValueOnce(old.promise).mockReturnValueOnce(current.promise);
    const chat = new ChatomChat({ client, userId: "actor-a" });
    const oldRequest = chat.recoverChannel("c");
    chat.setUser("actor-b");
    const currentRequest = chat.recoverChannel("c");
    expect(recover).toHaveBeenCalledTimes(2);
    current.resolve(recovery([serverMessage({ id: "current" })]));
    await currentRequest;
    old.resolve(recovery([serverMessage({ id: "old" })]));
    await oldRequest;
    expect(chat.store.messages("c").map((message) => message.id)).toEqual(["current"]);
  });

  it("keeps a gap when an actor change discards notices buffered by recovery", async () => {
    const old = deferred<RecoverySnapshot>();
    const client = new ChatomClient({ baseUrl: BASE });
    const recover = vi.spyOn(client.channels, "recover").mockReturnValueOnce(old.promise).mockRejectedValueOnce(new Error("offline"));
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, transport, userId: "actor-a" });
    chat.ensureChannelSubscription("c");
    const request = chat.recoverChannel("c");
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", serverMessage({ id: "buffered" })));
    chat.setUser("actor-b");
    old.resolve(recovery([serverMessage({ id: "old" })]));
    await request;
    await vi.waitFor(() => { expect(recover).toHaveBeenCalledTimes(2); });
    expect(chat.store.messages("c")).toEqual([]);
    expect(chat.store.recovery("c")).toBe("gap");
    chat.disconnect();
  });

  it("starts a fresh watched recovery after an actor change cancels an older snapshot", async () => {
    const old = deferred<RecoverySnapshot>();
    const fresh = deferred<RecoverySnapshot>();
    const client = new ChatomClient({ baseUrl: BASE });
    const recover = vi.spyOn(client.channels, "recover").mockReturnValueOnce(old.promise).mockReturnValueOnce(fresh.promise);
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, transport, userId: "actor-a" });
    chat.ensureChannelSubscription("c");
    const oldRequest = chat.recoverChannel("c");
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", serverMessage({ id: "buffered" })));
    chat.setUser("actor-b");
    await vi.waitFor(() => { expect(recover).toHaveBeenCalledTimes(2); });
    fresh.resolve(recovery([serverMessage({ id: "fresh" })]));
    await vi.waitFor(() => { expect(chat.store.messages("c").map((message) => message.id)).toEqual(["fresh"]); });
    old.resolve(recovery([serverMessage({ id: "old" })]));
    await oldRequest;
    expect(chat.store.messages("c").map((message) => message.id)).toEqual(["fresh"]);
    chat.disconnect();
  });

  it("does not start actor-change recovery after disconnect", async () => {
    const old = deferred<RecoverySnapshot>();
    const client = new ChatomClient({ baseUrl: BASE });
    const recover = vi.spyOn(client.channels, "recover").mockReturnValueOnce(old.promise);
    const chat = new ChatomChat({ client, transport: new FakeTransport(), userId: "actor-a" });
    chat.ensureChannelSubscription("c");
    const oldRequest = chat.recoverChannel("c");
    chat.setUser("actor-b");
    chat.disconnect();
    await Promise.resolve();
    expect(recover).toHaveBeenCalledTimes(1);
    old.resolve(recovery([serverMessage({ id: "old" })]));
    await oldRequest;
    expect(chat.store.messages("c")).toEqual([]);
  });

  it("coalesces consecutive actor changes into one fresh watched recovery", async () => {
    const old = deferred<RecoverySnapshot>();
    const client = new ChatomClient({ baseUrl: BASE });
    const recover = vi.spyOn(client.channels, "recover").mockReturnValueOnce(old.promise).mockResolvedValue(recovery([serverMessage({ id: "fresh" })]));
    const chat = new ChatomChat({ client, transport: new FakeTransport(), userId: "actor-a" });
    chat.ensureChannelSubscription("c");
    const oldRequest = chat.recoverChannel("c");
    chat.setUser("actor-b");
    chat.setUser("actor-c");
    await vi.waitFor(() => { expect(recover).toHaveBeenCalledTimes(2); });
    await vi.waitFor(() => { expect(chat.store.messages("c").map((message) => message.id)).toEqual(["fresh"]); });
    old.resolve(recovery([serverMessage({ id: "old" })]));
    await oldRequest;
    expect(recover).toHaveBeenCalledTimes(2);
    expect(chat.store.messages("c").map((message) => message.id)).toEqual(["fresh"]);
    chat.disconnect();
  });

  it("does not repeat a new actor recovery already started after the transition", async () => {
    const old = deferred<RecoverySnapshot>();
    const fresh = deferred<RecoverySnapshot>();
    const client = new ChatomClient({ baseUrl: BASE });
    const recover = vi.spyOn(client.channels, "recover").mockReturnValueOnce(old.promise).mockReturnValueOnce(fresh.promise).mockRejectedValue(new Error("offline"));
    const chat = new ChatomChat({ client, transport: new FakeTransport(), userId: "actor-a" });
    chat.ensureChannelSubscription("c");
    const oldRequest = chat.recoverChannel("c");
    chat.setUser("actor-b");
    const freshRequest = chat.recoverChannel("c");
    await Promise.resolve();
    fresh.resolve(recovery([serverMessage({ id: "fresh" })]));
    await freshRequest;
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(recover).toHaveBeenCalledTimes(2);
    expect(chat.store.recovery("c")).toBe("current");
    old.resolve(recovery([serverMessage({ id: "old" })]));
    await oldRequest;
    expect(chat.store.messages("c").map((message) => message.id)).toEqual(["fresh"]);
    chat.disconnect();
  });

  it("ignores a recovery response completed after disconnect", async () => {
    const pending = deferred<RecoverySnapshot>();
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.channels, "recover").mockReturnValue(pending.promise);
    const chat = new ChatomChat({ client });
    const request = chat.recoverChannel("c");
    chat.disconnect();
    const before = chat.store.snapshot();
    pending.resolve(recovery([serverMessage({ id: "stale" })]));
    await request;
    expect(chat.store.snapshot()).toBe(before);
  });

  it("keeps a newer clear authoritative when an older connection response arrives", async () => {
    const pending = deferred<RecoverySnapshot>();
    const client = new ChatomClient({ baseUrl: BASE });
    const clear = { ...recovery([], "clear"), checkpoint: "current-checkpoint" };
    const recover = vi.spyOn(client.channels, "recover").mockReturnValueOnce(pending.promise).mockResolvedValue(clear);
    const chat = new ChatomChat({ client });
    const older = chat.recoverChannel("c");
    chat.disconnect();
    chat.connect();
    await chat.recoverChannel("c");
    const cleared = chat.store.snapshot();
    pending.resolve({ ...recovery([serverMessage({ id: "revoked" })]), checkpoint: "obsolete-checkpoint" });
    await older;
    expect(chat.store.snapshot()).toBe(cleared);
    expect(chat.store.messages("c")).toEqual([]);
    expect(chat.store.channel("c")).toBeUndefined();
    await chat.recoverChannel("c");
    expect(recover.mock.calls[2]?.[1]?.checkpoint).toBe("current-checkpoint");
    chat.disconnect();
  });

  it("does not let an old recovery cleanup erase the newer in-flight request", async () => {
    const first = deferred<RecoverySnapshot>();
    const second = deferred<RecoverySnapshot>();
    const client = new ChatomClient({ baseUrl: BASE });
    const recover = vi.spyOn(client.channels, "recover").mockReturnValueOnce(first.promise).mockReturnValue(second.promise);
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, transport });
    const older = chat.recoverChannel("c");
    chat.disconnect();
    chat.ensureChannelSubscription("c");
    const newer = chat.recoverChannel("c");
    first.resolve(recovery([]));
    await older;
    const stillPending = chat.recoverChannel("c");
    transport.emit(channelName("c"), "message.created", {
      ...eventEnvelope("message.created", { id: "buffered", channel_id: "c", sender: { type: "user", id: "7" }, type: "regular", body: "new", content: textDoc("new") }),
      chatomposition: 2, chatomrevision: 2,
    });
    const whilePending = chat.store.messages("c");
    second.resolve(recovery([serverMessage({ id: "current" })]));
    await Promise.all([newer, stillPending]);
    expect(whilePending).toEqual([]);
    expect(recover).toHaveBeenCalledTimes(2);
    expect(chat.store.messages("c").map((message) => message.id)).toEqual(["buffered", "current"]);
    chat.disconnect();
  });

  it.each(["first", "more"] as const)("does not restore a cleared channel from an older %s history response", async (kind) => {
    const client = new ChatomClient({ baseUrl: BASE });
    const initial = recovery([serverMessage({ id: "visible" })]);
    initial.history_cursor = "older";
    const recover = vi.spyOn(client.channels, "recover").mockResolvedValue(initial);
    const pending = deferred<Awaited<ReturnType<typeof client.messages.list>>>();
    vi.spyOn(client.messages, "list").mockReturnValue(pending.promise);
    const chat = new ChatomChat({ client });
    const channel = chat.channel("c");
    await channel.watch();
    const history = kind === "first" ? channel.loadFirstPage() : channel.loadMore();
    recover.mockResolvedValue(recovery([], "clear"));
    await chat.recoverChannel("c");
    pending.resolve(page([serverMessage({ id: "revoked" })], "stale-cursor"));
    await history;
    expect(chat.store.messages("c")).toEqual([]);
    expect(chat.store.channel("c")).toBeUndefined();
    expect(chat.store.cursor("c").loaded).toBe(false);
  });

  it("does not let a failed old watch unsubscribe the new connection", async () => {
    const first = deferred<RecoverySnapshot>();
    const second = deferred<RecoverySnapshot>();
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.channels, "recover").mockReturnValueOnce(first.promise).mockReturnValue(second.promise);
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, transport });
    chat.connect();
    const older = chat.channel("c").watch();
    const failed = expect(older).rejects.toThrow("old connection");
    chat.disconnect();
    chat.connect();
    const newer = chat.channel("c").watch();
    first.reject(new Error("old connection"));
    await failed;
    const subscribed = transport.hasSubscription(channelName("c"));
    second.resolve(recovery([]));
    await newer;
    expect(subscribed).toBe(true);
    chat.disconnect();
  });

  it("keeps a new watch subscribed when an older connection's watch is released", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.channels, "recover").mockResolvedValue(recovery([]));
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, transport });
    const older = await chat.channel("c").watch();
    chat.disconnect();
    await chat.channel("c").watch();
    older.unsubscribe();
    expect(transport.hasSubscription(channelName("c"))).toBe(true);
    chat.disconnect();
  });

  it("clears unread state only for the authoritatively removed channel", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.channels, "recover").mockResolvedValue(recovery([], "clear"));
    const chat = new ChatomChat({ client });
    chat.store.applyMessageRead("c", "7", undefined, 5);
    chat.store.applyMessageRead("other", "7", undefined, 3);
    await chat.recoverChannel("c");
    expect(chat.store.snapshot().unreadCounts?.c).toBeUndefined();
    expect(chat.store.snapshot().unreadCounts?.other).toEqual({ "user:7": 3 });
  });
});
it("preserves notices when a channel is detached and reattached during recovery", async () => {
  const old = deferred<RecoverySnapshot>();
  const client = new ChatomClient({ baseUrl: BASE });
  vi.spyOn(client.channels, "recover")
    .mockReturnValueOnce(old.promise)
    .mockResolvedValueOnce(recovery([serverMessage({ id: "fresh" })]))
    .mockResolvedValue(recovery([serverMessage({ id: "fresh" }), serverMessage({ id: "notice" })]));
  const transport = new FakeTransport();
  const chat = new ChatomChat({ client, transport, userId: "A" });
  chat.acquireChannelWatch("c");
  const first = chat.recoverChannel("c");
  chat.releaseChannelWatch("c");
  chat.acquireChannelWatch("c");
  const second = chat.recoverChannel("c");
  transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", serverMessage({ id: "notice" })));
  old.resolve(recovery([]));
  await Promise.all([first, second]);
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(chat.store.messages("c").map((message) => message.id)).toContain("notice");
  chat.disconnect();
});

describe("ChatomChat — watch + live receive", () => {
  it("loads the first page and receives a live message via the transport", async () => {
    const snapshot = recovery([serverMessage({ id: "m1" })]);
    if (snapshot.channel) {
      snapshot.channel.frozen = true;
      snapshot.channel.settings = { topic: "important" };
    }
    snapshot.members = [
      {
        channel_id: "c",
        member: { type: "user", id: "42" },
        role: "owner",
        revision: 2,
        notifications: false,
        joined_at: "2026-06-30T09:00:00Z",
        left_at: null,
        muted_until: null,
        last_read_at: null,
        last_read_message_id: null,
      },
    ];
    const fake = makeFetch([{ json: snapshot }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, transport, userId: "42" });
    chat.connect();

    const ch = chat.channel("c");
    const { messages } = await ch.watch();
    expect(messages.get().map((m) => m.id)).toEqual(["m1"]);
    expect(chat.store.channel("c")?.settings).toEqual({ topic: "important" });
    expect(chat.store.channel("c")?.frozen).toBe(true);
    expect(ch.members()[0]?.notifications).toBe(false);

    // A peer's message arrives over the socket.
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      id: "m2",
      channel_id: "c",
      sender: { type: "user", id: "99" },
      type: "regular",
      body: "yo",
    }));
    expect(messages.get().map((m) => m.id)).toEqual(["m2", "m1"]);
  });
});

describe("ChatomChat — optimistic send + broadcast dedup", () => {
  it("send shows pending, then dedups when its own broadcast echoes back", async () => {
    const fake = makeFetch([
      { json: recovery([]) }, // watch: empty authoritative snapshot
      {
        status: 201,
        json: serverMessage({ id: "server-1", client_message_id: "cmid-1" }),
      },
    ]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const transport = new FakeTransport();
    const chat = new ChatomChat({
      client,
      transport,
      userId: "42",
      generateId: () => "cmid-1",
    });
    chat.connect();

    const ch = chat.channel("c");
    const { messages } = await ch.watch();

    const handle = ch.send("hello");
    expect(messages.get()).toHaveLength(1);
    expect(messages.get()[0]?._local?.status).toBe("pending");

    // The server's own broadcast arrives carrying client_message_id (dedup).
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      id: "server-1",
      channel_id: "c",
      sender: { type: "user", id: "42" },
      type: "regular",
      body: "hello",
      client_message_id: "cmid-1",
    }));

    await handle.result;

    const list = messages.get();
    expect(list).toHaveLength(1);
    expect(list[0]?.id).toBe("server-1");
    expect(list[0]?._local).toBeUndefined();
  });

  it("throws on send without a actor identifier", () => {
    const fake = makeFetch([]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const chat = createChatomChat({ client, transport: new FakeTransport() });
    expect(() => chat.channel("c").send("x")).toThrow(/actor identifier/);
  });
});

describe("ChatomChat — loadMore cursor paging", () => {
  it("stitches an older page onto the history via the cursor", async () => {
    const fake = makeFetch([
      {
        json: {
          ...recovery([
            serverMessage({ id: "m3", created_at: "2026-06-30T10:03:00.000Z" }),
          ]),
          history_cursor: "CURSOR2",
          history_continuation: "2",
        },
      },
      {
        json: page(
          [
            serverMessage({ id: "m2", created_at: "2026-06-30T10:02:00.000Z" }),
            serverMessage({ id: "m1", created_at: "2026-06-30T10:01:00.000Z" }),
          ],
          null,
        ),
      },
    ]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const chat = new ChatomChat({
      client,
      transport: new FakeTransport(),
      userId: "42",
    });

    const ch = chat.channel("c");
    await ch.watch();
    expect(ch.cursor.get().hasMore).toBe(true);

    const more = await ch.loadMore();
    expect(more).toBe(true);
    expect(ch.messages.get().map((m) => m.id)).toEqual(["m3", "m2", "m1"]);
    expect(ch.cursor.get().hasMore).toBe(false);

    // The second loadMore call sees no more history and short-circuits (no fetch).
    const again = await ch.loadMore();
    expect(again).toBe(false);
    expect(fake.calls).toHaveLength(2);

    // The loadMore request carried the stored cursor.
    const secondUrl = new URL(required(fake.calls[1]).url);
    expect(secondUrl.searchParams.get("cursor")).toBe("CURSOR2");
  });
});

describe("ChatomChat — reconnect reconcile", () => {
  it("reloads the freshest page on reconnect, recovering messages missed in the gap", async () => {
    const fake = makeFetch([
      {
        json: recovery([
          serverMessage({ id: "m1", created_at: "2026-06-30T10:00:00.000Z" }),
        ]),
      },
      // reconcile fetch after reconnect: m2 was broadcast during the disconnect
      {
        json: recovery([
          serverMessage({ id: "m2", created_at: "2026-06-30T10:01:00.000Z" }),
          serverMessage({ id: "m1", created_at: "2026-06-30T10:00:00.000Z" }),
        ]),
      },
    ]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, transport, userId: "42" });
    chat.connect();

    const ch = chat.channel("c");
    await ch.watch();
    expect(ch.messages.get().map((m) => m.id)).toEqual(["m1"]);

    // Drop and recover — onReconnect triggers the reconcile reload.
    transport.drop();
    transport.restore();

    // Let the async reconcile settle.
    await new Promise((r) => setTimeout(r, 0));

    expect(ch.messages.get().map((m) => m.id)).toEqual(["m2", "m1"]);
    expect(fake.calls).toHaveLength(2);
    expect(fake.last().url).toContain("/channels/c/recovery");
  });

  it("clears channel data when recovery reports revoked membership", async () => {
    const fake = makeFetch([
      { json: recovery([serverMessage({ id: "private" })]) },
      { json: recovery([], "clear") },
    ]);
    const transport = new FakeTransport();
    const chat = new ChatomChat({
      client: new ChatomClient({ baseUrl: BASE, fetch: fake.fetch }),
      transport,
    });
    chat.connect();
    const handle = chat.channel("c");
    await handle.watch();
    transport.drop();
    transport.restore();
    await new Promise((r) => setTimeout(r, 0));
    expect(handle.messages.get()).toEqual([]);
    expect(chat.store.channel("c")).toBeUndefined();
  });

  it("replaces stale rows after a position gap and replays notices buffered during the snapshot", async () => {
    let finishRecovery: ((response: Response) => void) | undefined;
    let recoveryCalls = 0;
    const fake = makeFetch([
      { json: recovery([serverMessage({ id: "stale" })]) },
    ]);
    const fetch: typeof fake.fetch = (url, init) => {
      if (url.includes("/recovery")) {
        recoveryCalls += 1;
        if (recoveryCalls > 1) {
          return new Promise<Response>((resolve) => {
            finishRecovery = resolve;
          });
        }
      }
      return fake.fetch(url, init);
    };
    const transport = new FakeTransport();
    const chat = new ChatomChat({
      client: new ChatomClient({ baseUrl: BASE, fetch }),
      transport,
    });
    chat.connect();
    const handle = chat.channel("c");
    await handle.watch();
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      type: "chatom.message.created",
      id: "one",
      chatomposition: 1,
      chatomrevision: 1,
      data: {
        id: "one",
        channel_id: "c",
        sender: { type: "user", id: "42" },
        type: "regular",
        body: "one",
        content: textDoc("one"),
      },
    }));
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      type: "chatom.message.created",
      id: "three",
      chatomposition: 3,
      chatomrevision: 1,
      data: {
        id: "three",
        channel_id: "c",
        sender: { type: "user", id: "42" },
        type: "regular",
        body: "three",
        content: textDoc("three"),
      },
    }));
    expect(chat.store.recovery("c")).toBe("gap");
    await new Promise((r) => setTimeout(r, 0));
    expect(finishRecovery).toBeTypeOf("function");
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      type: "chatom.message.created",
      id: "four",
      chatomposition: 4,
      chatomrevision: 1,
      data: {
        id: "four",
        channel_id: "c",
        sender: { type: "user", id: "42" },
        type: "regular",
        body: "four",
        content: textDoc("four"),
      },
    }));
    finishRecovery?.(
      new Response(
        JSON.stringify({
          ...recovery([
            serverMessage({ id: "three", body: "three", revision: 1 }),
            serverMessage({ id: "one", body: "one", revision: 1 }),
          ]),
          high_position: 3,
        }),
        { headers: { "Content-Type": "application/json" } },
      ),
    );
    await new Promise((r) => setTimeout(r, 0));
    expect(handle.messages.get().map((m) => m.id)).toEqual([
      "four",
      "three",
      "one",
    ]);
    expect(chat.store.recovery("c")).toBe("current");
  });

  it("refreshes again for an unordered reaction arriving during a snapshot", async () => {
    let finishSecond: ((response: Response) => void) | undefined;
    let recoveryCalls = 0;
    const m = serverMessage({ id: "m1" });
    const authoritative = recovery([m]);
    authoritative.reactions = [
      {
        id: "r1",
        message_id: "m1",
        reactor: { type: "user", id: "99" },
        emoji: "👍",
      },
    ];
    const fake = makeFetch([{ json: recovery([m]) }, { json: authoritative }]);
    const fetch: typeof fake.fetch = (url, init) => {
      if (url.includes("/recovery")) {
        recoveryCalls += 1;
        if (recoveryCalls === 2)
          return new Promise<Response>((resolve) => {
            finishSecond = resolve;
          });
      }
      return fake.fetch(url, init);
    };
    const transport = new FakeTransport();
    const chat = new ChatomChat({
      client: new ChatomClient({ baseUrl: BASE, fetch }),
      transport,
    });
    chat.connect();
    const handle = chat.channel("c");
    await handle.watch();
    transport.drop();
    transport.restore();
    await new Promise((r) => setTimeout(r, 0));
    expect(finishSecond).toBeTypeOf("function");
    transport.emit(channelName("c"), "reaction.added", eventEnvelope("reaction.added", {
      type: "chatom.reaction.added",
      id: "r1",
      data: {
        message_id: "m1",
        channel_id: "c",
        reactor: { type: "user", id: "99" },
        emoji: "👍",
      },
    }));
    finishSecond?.(
      new Response(JSON.stringify(recovery([m])), {
        headers: { "Content-Type": "application/json" },
      }),
    );
    await new Promise((r) => setTimeout(r, 0));
    expect(recoveryCalls).toBe(3);
    expect(handle.messages.get()[0]?.reaction_summary).toEqual({ "👍": 1 });
  });
});

describe("ChatomChat — channels.watch", () => {
  it("reports a failed refresh to both channel list consumers", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    const old = deferred<Awaited<ReturnType<typeof client.channels.list>>>();
    const fresh = deferred<Awaited<ReturnType<typeof client.channels.list>>>();
    vi.spyOn(client.channels, "list").mockReturnValueOnce(old.promise).mockReturnValueOnce(fresh.promise);
    const chat = new ChatomChat({ client });
    const first = chat.channels.watch();
    const second = chat.channels.watch();
    old.resolve(page([]));
    await old.promise;
    fresh.reject(new Error("refresh failed"));

    await Promise.all([first, second].map((request) => expect(request).rejects.toThrow("refresh failed")));
    chat.disconnect();
  });

  it("finishes both consumers when the newest list arrives before a stalled request", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    const old = deferred<Awaited<ReturnType<typeof client.channels.list>>>();
    vi.spyOn(client.channels, "list").mockReturnValueOnce(old.promise).mockResolvedValueOnce(page([]));
    const chat = new ChatomChat({ client });
    const first = chat.channels.watch();
    const second = chat.channels.watch();
    await second;
    expect((await first).channels.get()).toEqual([]);
    old.reject(new Error("obsolete"));
    chat.disconnect();
  });

  it("discards a late page and its cursor once a newer listing has started", async () => {
    const fake = makeFetch([
      { json: { ...page([], "older"), data: [{ ...recovery([]).channel, name: "stale" }] } },
      { json: { ...page([]), data: [{ ...recovery([]).channel, name: "current" }] } },
      { json: page([]) },
    ]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const chat = new ChatomChat({ client });
    await Promise.all([chat.channels.watch(), chat.channels.watch()]);
    expect(fake.calls).toHaveLength(2);
    expect(chat.store.channel("c")?.name).toBe("current");
    chat.disconnect();
  });

  it("loads the channel list into a signal", async () => {
    const fake = makeFetch([
      {
        json: {
          data: [
            {
              locked_at: null,
              title: null,
              id: "a",
              type: "group",
              name: "A",
              frozen: false,
              member_count: 1,
              settings: null,
              extra_data: null,
              last_message_at: null,
              archived_at: null,
              created_at: "2026-01-01T00:00:00Z",
              updated_at: "2026-01-01T00:00:00Z",
            },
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
    const chat = new ChatomChat({ client, transport: new FakeTransport() });

    const { channels } = await chat.channels.watch();
    expect(channels.get().map((c) => c.id)).toEqual(["a"]);
  });
});

describe("ChannelHandle actions and lifecycle", () => {
  it("uses observed message revisions and facade space on channel actions", async () => {
    const message = serverMessage({ id: "m /1", revision: 7 });
    const fake = makeFetch([
      { json: { data: {} } }, { status: 204 }, { json: { data: {} } }, { status: 204 },
      { json: { data: { ...message, body: "edited", revision: 8 } } }, { status: 204 },
      { json: { channel_id: "c", unread_count: 2 } }, { status: 204 }, { status: 204 },
      { json: { data: { count: 2 } } },
    ]);
    const chat = createChatomChat({ client: new ChatomClient({ baseUrl: BASE, fetch: fake.fetch }), userId: "42", space: "team /one" });
    chat.store.upsertMessage(message);
    const ch = chat.channel("c");
    await ch.react(message.id, "👍");
    await ch.unreact(message.id, "👍");
    await ch.pin(message.id);
    await ch.unpin(message.id);
    expect(await ch.edit(message.id, "edited")).toMatchObject({ body: "edited", revision: 8 });
    await ch.deleteMessage(message.id, "everyone");
    await ch.markRead(message.id);
    await ch.startTyping();
    await ch.stopTyping();
    const action = ch.extensionAction(message.id, "node /1", { actionId: "vote", idempotencyKey: "vote-1", space: "override" });
    await expect(action.result).resolves.toEqual({ count: 2 });
    expect(fake.calls.map((call) => [call.method, new URL(call.url).pathname])).toEqual([
      ["POST", "/api/v1/chatom/messages/m%20%2F1/reactions"], ["DELETE", "/api/v1/chatom/messages/m%20%2F1/reactions"],
      ["POST", "/api/v1/chatom/messages/m%20%2F1/pin"], ["DELETE", "/api/v1/chatom/messages/m%20%2F1/pin"],
      ["PATCH", "/api/v1/chatom/messages/m%20%2F1"], ["DELETE", "/api/v1/chatom/messages/m%20%2F1"],
      ["POST", "/api/v1/chatom/channels/c/read"], ["POST", "/api/v1/chatom/channels/c/typing/start"],
      ["POST", "/api/v1/chatom/channels/c/typing/stop"], ["POST", "/api/v1/chatom/messages/m%20%2F1/nodes/node%20%2F1/actions"],
    ]);
    expect(fake.calls.slice(0, -1).every((call) => new URL(call.url).searchParams.get("space") === "team /one")).toBe(true);
    expect(new URL(fake.last().url).searchParams.get("space")).toBe("override");
    expect(fake.calls[4]?.body).toEqual({ body: "edited", revision: 7 });
    expect(fake.calls[5]?.body).toEqual({ revision: 7, scope: "everyone" });
    expect(chat.store.snapshot().unreadCounts?.c?.["user:42"]).toBe(2);
    // HTTP acknowledgements cannot invent the next revision or a read watermark.
    expect(ch.messages.get()[0]?.revision).toBe(7);
    await expect(ch.edit("unknown", "x")).rejects.toThrow(/no revision/);
    await expect(ch.deleteMessage("unknown")).rejects.toThrow(/no revision/);
    expect(fake.calls).toHaveLength(10);
  });

  it("supports late actor resolution, failed retry and idempotent settlement", async () => {
    const fake = makeFetch([{ status: 503 }, { json: { data: serverMessage({ id: "saved" }) } }]);
    const chat = createChatomChat({ client: new ChatomClient({ baseUrl: BASE, fetch: fake.fetch }), space: "team", generateId: () => "stable" });
    const ch = chat.channel("c");
    expect(() => ch.retry("stable")).toThrow(/actor identifier/);
    chat.setUser("new-actor");
    const first = ch.send({ body: "hello", silent: true });
    expect(ch.messages.get()[0]?.sender).toEqual({ type: "user", id: "new-actor" });
    await expect(first.result).rejects.toThrow();
    const retry = ch.retry(first.localId);
    expect(retry?.clientMessageId).toBe("stable");
    expect(ch.messages.get()[0]?._local?.status).toBe("pending");
    await retry?.result;
    expect(ch.messages.get().map((message) => message.id)).toEqual(["saved"]);
    expect(ch.retry("saved")).toBeUndefined();
    expect(fake.calls.every((call) => new URL(call.url).searchParams.get("space") === "team")).toBe(true);
    expect(fake.calls[1]?.body).toEqual(fake.calls[0]?.body);
    expect(fake.calls[1]?.body).toMatchObject({ body: "hello", silent: true, client_message_id: "stable" });
  });

  it("subscribes to the channel names of its tenant", () => {
    const transport = new FakeTransport();
    const chat = createChatomChat({ client: new ChatomClient({ baseUrl: BASE, fetch: makeFetch([]).fetch }), transport, space: "team", tenant: "acme" });
    chat.ensureChannelSubscription("c");
    expect(chat.channel("c").presenceChannel()).toBe("chatom.tenant.acme.chatom.space.team.channel.c");
    expect(transport.hasSubscription("chatom.tenant.acme.chatom.space.team.channel.c")).toBe(true);
    expect(transport.hasSubscription("chatom.space.team.channel.c")).toBe(false);
  });

  it("exposes reactive signals and releases subscriptions on unsubscribe and disconnect", async () => {
    const fake = makeFetch([{ json: recovery([]) }, { json: page([serverMessage({ id: "history" })], "older") }, { json: page([]) }]);
    const transport = new FakeTransport();
    const chat = createChatomChat({ client: new ChatomClient({ baseUrl: BASE, fetch: fake.fetch }), transport, space: "team", pageSize: 3 });
    const listener = vi.fn();
    const stopState = chat.subscribe(listener);
    const ch = chat.channel("c");
    const watched = await ch.watch();
    chat.ensureChannelSubscription("c");
    expect(transport.hasSubscription(ch.presenceChannel())).toBe(true);
    ch.applyEvent("typing.started", eventEnvelope("typing.started", { channel_id: "c", actor: { type: "user", id: "42" }, ttl_seconds: 10 }));
    ch.applyEvent("presence.changed", eventEnvelope("presence.changed", { actor: { type: "user", id: "42" }, online: true }));
    expect(ch.typing.get()).toEqual(["user:42"]);
    expect(ch.presence.get()).toEqual(["user:42"]);
    await ch.loadFirstPage();
    expect(ch.cursor.get()).toEqual({ loaded: true, hasMore: true, nextCursor: "older" });
    expect(new URL(fake.last().url).searchParams.get("limit")).toBe("3");
    expect(new URL(fake.last().url).searchParams.get("space")).toBe("team");
    expect(await ch.loadMore()).toBe(false);
    watched.unsubscribe(); watched.unsubscribe();
    expect(transport.hasSubscription(ch.presenceChannel())).toBe(false);
    stopState(); listener.mockClear();
    ch.applyEvent("typing.stopped", eventEnvelope("typing.stopped", { channel_id: "c", actor: { type: "user", id: "42" } }));
    expect(listener).not.toHaveBeenCalled();
    chat.connect(); chat.disconnect();
    expect(transport.state()).toBe("closed");
  });

  it("does not count a watch if the transport rejects the subscription", async () => {
    const transport = new FakeTransport();
    vi.spyOn(transport, "subscribe").mockImplementationOnce(() => { throw new Error("offline"); });
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.channels, "recover").mockResolvedValue(recovery([]));
    const chat = new ChatomChat({ client, transport });

    await expect(chat.channel("c").watch()).rejects.toThrow("offline");
    const retry = await chat.channel("c").watch();
    retry.unsubscribe();
    expect(transport.hasSubscription(channelName("c"))).toBe(false);
    chat.disconnect();
  });

  it.each(["first", "more"] as const)("drops pending %s history after an actor change without losing the watch", async (kind) => {
    const transport = new FakeTransport();
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.channels, "recover").mockResolvedValue({ ...recovery([]), history_cursor: "older" });
    vi.spyOn(client.messages, "list").mockResolvedValue(page([serverMessage({ id: "late" })]));
    const chat = new ChatomChat({ client, transport, userId: "a" });
    const channel = chat.channel("c");
    const watch = await channel.watch();
    const pending = kind === "first" ? channel.loadFirstPage() : channel.loadMore();
    chat.setUser("b");
    chat.setUser("a");
    await pending;

    expect(chat.store.messages("c")).toEqual([]);
    expect(chat.store.cursor("c").nextCursor).toBe("older");
    watch.unsubscribe();
    expect(transport.hasSubscription(channelName("c"))).toBe(false);
    chat.disconnect();
  });

  it("does not commit an older cursor when a message listener releases the watch", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.channels, "recover").mockResolvedValue({ ...recovery([]), history_cursor: "before" });
    vi.spyOn(client.messages, "list").mockResolvedValue(page([serverMessage({ id: "m1" })], "after"));
    const chat = new ChatomChat({ client, transport: new FakeTransport() });
    const handle = chat.channel("c");
    const watched = await handle.watch();
    const stop = watched.messages.subscribe(() => { watched.unsubscribe(); });
    expect(await handle.loadMore()).toBe(false);
    expect(handle.cursor.get().nextCursor).toBe("before");
    stop();
    chat.disconnect();
  });

  it("stops a pending channel listing when the actor changes", async () => {
    const fake = makeFetch([{ json: { ...page([], "older"), data: [recovery([]).channel] } }, { json: page([]) }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const chat = new ChatomChat({ client, userId: "a" });
    const pending = chat.channels.watch();
    chat.setUser("b");
    const { channels } = await pending;
    expect(channels.get()).toEqual([]);
    expect(fake.calls).toHaveLength(1);
    chat.disconnect();
  });

  it("tears down a failed watch and can try again", async () => {
    const fake = makeFetch([{ status: 503 }, { json: recovery([]) }]);
    const transport = new FakeTransport();
    const chat = createChatomChat({ client: new ChatomClient({ baseUrl: BASE, fetch: fake.fetch }), transport });
    await expect(chat.channel("c").watch()).rejects.toThrow();
    expect(transport.hasSubscription(channelName("c"))).toBe(false);
    const watch = await chat.channel("c").watch();
    expect(watch.messages.get()).toEqual([]);
    chat.disconnect();
    expect(transport.hasSubscription(channelName("c"))).toBe(false);
  });

  it("routes future events to diagnostics and uses an inherited space for extension actions", async () => {
    const unknown = vi.fn();
    const fake = makeFetch([{ json: { data: { updated: true } } }, { json: { unread_count: 0 } }, { status: 204 }]);
    const chat = createChatomChat({ client: new ChatomClient({ baseUrl: BASE, fetch: fake.fetch }), space: "team", onUnknownEvent: unknown });
    const ch = chat.channel("c");
    ch.applyEvent("future", eventEnvelope("chatom.future.event", { key: "value" }));
    expect(unknown).toHaveBeenCalledOnce();
    await ch.extensionAction("missing", "node", { actionId: "change", generateId: () => "generated" }).result;
    expect(new URL(fake.last().url).searchParams.get("space")).toBe("team");
    await ch.markRead();
    expect(fake.last().body).toEqual({});
    chat.store.upsertMessage(serverMessage({ id: "m1" }));
    await ch.deleteMessage("m1");
    expect(fake.last().body).toEqual({ revision: 1 });
    expect(chat.channels.signal().get()).toEqual([]);
  });

  it("fences history reads across replacement recovery and ignores stale watch unsubscribes", async () => {
    let resolveHistory: ((res: Response) => void) | undefined;
    const transport = new FakeTransport();
    const client = new ChatomClient({
      baseUrl: BASE,
      fetch: (url) => {
        if (url.includes("/recovery")) {
          return Promise.resolve(
            new Response(JSON.stringify(recovery([serverMessage({ id: "recovered", position: 5 })])), {
              status: 200,
              headers: { "content-type": "application/json" },
            }),
          );
        }
        return new Promise<Response>((resolve) => {
          resolveHistory = resolve;
        });
      },
    });
    const chat = createChatomChat({ client, transport });
    const ch = chat.channel("c");
    const firstWatch = await ch.watch();
    firstWatch.unsubscribe();
    expect(transport.hasSubscription(ch.presenceChannel())).toBe(false);

    const secondWatch = await ch.watch();
    // Stale unsubscribe from the first watch must not tear down the second watch.
    firstWatch.unsubscribe();
    expect(transport.hasSubscription(ch.presenceChannel())).toBe(true);

    const pendingPage = ch.loadFirstPage();
    await chat.recoverChannel("c");
    resolveHistory?.(
      new Response(JSON.stringify(page([serverMessage({ id: "stale-page", position: 1 })], "stale-cursor")), {
        status: 200,
        headers: { "content-type": "application/json" },
      }),
    );
    await pendingPage;

    expect(ch.messages.get().map((m) => m.id)).toEqual(["recovered"]);
    expect(ch.cursor.get().nextCursor).toBeNull();
    secondWatch.unsubscribe();
  });
});

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}

describe("review regressions", () => {
  it("settles a pending placeholder when recovery already contains the committed send", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    const canonical = serverMessage({ id: "committed", client_message_id: "client-send" });
    const pending = deferred<Message>();
    vi.spyOn(client.messages, "send").mockReturnValue(pending.promise);
    vi.spyOn(client.channels, "recover").mockResolvedValue(recovery([canonical]));
    const chat = new ChatomChat({ client, userId: "42", generateId: () => "client-send" });
    const sent = chat.channel("c").send("saved");
    await chat.recoverChannel("c");
    expect(chat.store.messages("c").map((message) => message.id)).toEqual(["committed"]);
    pending.resolve(canonical);
    await sent.result;
    expect(chat.store.messages("c")).toHaveLength(1);
    chat.disconnect();
  });
  it("keeps a second watch alive when the first teardown is called twice", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.channels, "recover").mockResolvedValue(recovery([]));
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, transport });
    const first = await chat.channel("c").watch();
    const second = await chat.channel("c").watch();
    first.unsubscribe();
    first.unsubscribe();
    expect(transport.hasSubscription(channelName("c"))).toBe(true);
    second.unsubscribe();
    expect(transport.hasSubscription(channelName("c"))).toBe(false);
    chat.disconnect();
  });

  it("walks every channel cursor and retains the configured space", async () => {
    const channel = recovery([]).channel;
    const fake = makeFetch([
      { json: { data: [{ ...channel, id: "a" }], meta: { next_cursor: "second" } } },
      { json: { data: [{ ...channel, id: "b" }], meta: { next_cursor: null } } },
    ]);
    const chat = new ChatomChat({ client: new ChatomClient({ baseUrl: BASE, fetch: fake.fetch }), space: "staff" });
    const { channels } = await chat.channels.watch();
    expect(channels.get().map((row) => row.id)).toEqual(["a", "b"]);
    expect(new URL(fake.calls[1]?.url ?? "").searchParams.get("cursor")).toBe("second");
    expect(new URL(fake.calls[1]?.url ?? "").searchParams.get("space")).toBe("staff");
    chat.disconnect();
  });

  it("receives delete-for-self on the actor channel without applying another space's event", async () => {
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.channels, "recover").mockResolvedValue(recovery([serverMessage({ id: "m" })]));
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, transport, userId: "42" });
    chat.connect();
    await chat.channel("c").watch();
    chat.channel("c").applyEvent("message.updated", {
      ...eventEnvelope("message.updated", { id: "m", channel_id: "c", type: "regular", body: "edited", content: textDoc("edited") }),
      chatomrevision: 2,
    });
    const removed = { ...eventEnvelope("message.deleted", { id: "m", channel_id: "c", scope: "self" }), chatomrevision: 1 };
    transport.emit("chatom.user.user:42", "message.deleted", { ...removed, chatomspace: "another" });
    expect(chat.store.messages("c")).toHaveLength(1);
    transport.emit("chatom.user.user:42", "message.deleted", { ...removed, chatomspace: "default" });
    expect(chat.store.messages("c")).toHaveLength(0);
    chat.channel("c").applyEvent("message.updated", {
      ...eventEnvelope("message.updated", { id: "m", channel_id: "c", type: "regular", body: "later edit", content: textDoc("later edit") }),
      chatomrevision: 3,
    });
    chat.store.upsertMessages("c", [serverMessage({ id: "m", revision: 2 })]);
    chat.store.upsertMessage(serverMessage({ id: "m", revision: 2 }));
    chat.store.reconcileMessage("c", serverMessage({ id: "m", revision: 2 }));
    expect(chat.store.messages("c")).toHaveLength(0);
    chat.setUser("43");
    expect(transport.hasSubscription("chatom.user.user:42")).toBe(false);
    expect(transport.hasSubscription("chatom.user.user:43")).toBe(true);
    chat.disconnect();
    expect(transport.hasSubscription("chatom.user.user:43")).toBe(false);
  });

  it("preserves a mention, link marks and extension while editing adjacent text", async () => {
    const content = {
      schemaVersion: 1, type: "doc" as const,
      content: [
        { type: "paragraph", content: [
          { type: "text", text: "Hello ", marks: [{ type: "bold" }] },
          { type: "mention", attrs: { actorType: "user", actorId: "42", label: "@Ada" } },
          { type: "text", text: " " },
          { type: "link", attrs: { href: "https://example.test" }, content: [{ type: "text", text: "link" }] },
        ] },
        { type: "extension", attrs: { ext: "chatom.poll", instanceId: "poll-1", version: 1, fallbackText: "[Poll]", data: {} } },
      ],
    };
    const original = serverMessage({ id: "m", content, body: "Hello @Ada link\n\n[Poll]" });
    const fake = makeFetch([{ json: { data: original } }]);
    const chat = new ChatomChat({ client: new ChatomClient({ baseUrl: BASE, fetch: fake.fetch }) });
    chat.store.upsertMessage(original);
    await chat.channel("c").edit("m", "Welcome @Ada link\n\n[Poll]");
    expect(fake.last().body).toEqual({ revision: 1, content: {
      ...content, content: [
        { ...content.content[0], content: [
          { type: "text", text: "Welcome ", marks: [{ type: "bold" }] },
          ...((content.content[0] as { content: unknown[] }).content.slice(1)),
        ] },
        content.content[1],
      ],
    } });
    expect((content.content[0] as { content: { text?: string }[] }).content[0]?.text).toBe("Hello ");
    await expect(chat.channel("c").edit("m", "Hello @Someone link\n\n[Poll]")).rejects.toThrow("rich-text editor");
    expect(fake.calls).toHaveLength(1);
    chat.disconnect();
  });

  it("marks a channel gap when recovery fails after buffering live notices", async () => {
    const pending = deferred<RecoverySnapshot>();
    const client = new ChatomClient({ baseUrl: BASE });
    vi.spyOn(client.channels, "recover").mockReturnValueOnce(pending.promise);
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, transport, userId: "actor-a" });
    chat.ensureChannelSubscription("c");
    const attempt = chat.recoverChannel("c");
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", serverMessage({ id: "buffered" })));
    pending.reject(new Error("offline"));
    await expect(attempt).rejects.toThrow("offline");
    await Promise.resolve();
    expect(chat.store.recovery("c")).toBe("gap");
    chat.disconnect();
  });

  it("cancels in-flight message hydrations and clears recovery checkpoints on actor change", async () => {
    const hydrated = deferred<Message>();
    const client = new ChatomClient({ baseUrl: BASE });
    const recover = vi.spyOn(client.channels, "recover")
      .mockResolvedValueOnce({ ...recovery([]), checkpoint: "cp-actor-a" })
      .mockResolvedValueOnce({ ...recovery([]), checkpoint: "cp-actor-b" });
    vi.spyOn(client.messages, "get").mockReturnValueOnce(hydrated.promise);
    const chat = new ChatomChat({ client, transport: new FakeTransport(), userId: "actor-a" });

    await chat.recoverChannel("c");
    chat.store.requestMessageHydration("c", "m-partial", 1);
    chat.setUser("actor-b");

    hydrated.resolve(serverMessage({ id: "m-partial", body: "stale-actor-body" }));
    await Promise.resolve();
    await Promise.resolve();
    expect(chat.store.messages("c")).toEqual([]);

    await chat.recoverChannel("c");
    expect(recover.mock.calls[1]?.[1]).not.toHaveProperty("checkpoint");
    chat.disconnect();
  });
});

describe("ChatomChat — typed ActorRef acting identity", () => {
  it("subscribes to chatom.user.staff:42, tags optimistic sends, updates staff unread counts, and preserves actorType on setUser", async () => {
    const staff = { type: "staff", id: "42" };
    const sent = serverMessage({
      id: "m-srv",
      channel_id: "c",
      sender: staff,
      body: "hello staff",
      client_message_id: "cid-1",
    });
    const fake = makeFetch([
      { json: sent },
      {
        json: {
          channel_id: "c",
          member: staff,
          last_read_message_id: "m-srv",
          last_read_position: 1,
          unread_count: 0,
        },
      },
    ]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const transport = new FakeTransport();
    const chat = new ChatomChat({
      client,
      transport,
      actor: staff,
      generateId: () => "cid-1",
    });

    expect(chat.effectiveActor).toEqual(staff);
    expect(chat.effectiveUserId).toBe("42");

    chat.connect();
    expect(transport.hasSubscription("chatom.user.staff:42")).toBe(true);
    expect(transport.hasSubscription("chatom.user.user:42")).toBe(false);

    // Optimistic send authors placeholder with typed staff sender.
    const sentHandle = chat.channel("c").send("hello staff");
    expect(chat.store.messages("c")[0]?.sender).toEqual(staff);
    await sentHandle.result;

    // markRead updates the staff:42 unread bucket (leaving user:42 untouched).
    chat.store.applyMessageRead("c", staff, null, 3);
    chat.store.applyMessageRead("c", { type: "user", id: "42" }, null, 7);
    await chat.channel("c").markRead("m-srv");
    expect(chat.store.snapshot().unreadCounts?.c?.["staff:42"]).toBe(0);
    expect(chat.store.snapshot().unreadCounts?.c?.["user:42"]).toBe(7);

    // setUser keeps the current actorType ("staff"), while setActor switches both type and id.
    chat.setUser("99");
    expect(chat.effectiveActor).toEqual({ type: "staff", id: "99" });
    expect(transport.hasSubscription("chatom.user.staff:42")).toBe(false);
    expect(transport.hasSubscription("chatom.user.staff:99")).toBe(true);

    chat.setActor({ type: "bot", id: "7" });
    expect(chat.effectiveActor).toEqual({ type: "bot", id: "7" });
    expect(transport.hasSubscription("chatom.user.bot:7")).toBe(true);
    chat.disconnect();
  });

  it("combines actorType with userId when actor is not explicitly passed", () => {
    const client = new ChatomClient({ baseUrl: BASE });
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, transport, userId: "42", actorType: "staff" });
    chat.connect();
    expect(chat.effectiveActor).toEqual({ type: "staff", id: "42" });
    expect(transport.hasSubscription("chatom.user.staff:42")).toBe(true);
    chat.disconnect();
  });
});

describe("ChatomChat — channelNamer and custom eventHandlers", () => {
  it("uses custom channelNamer for channel subscriptions, presenceChannel, and user channel", () => {
    const client = new ChatomClient({ baseUrl: BASE });
    const transport = new FakeTransport();
    const chat = new ChatomChat({
      client,
      transport,
      actor: { type: "staff", id: "42" },
      channelNamer: {
        channel: (id) => `custom.room.${id}`,
        user: (actor) => `custom.inbox.${actor.type}.${actor.id}`,
      },
    });

    chat.connect();
    chat.ensureChannelSubscription("c-1");

    expect(transport.hasSubscription("custom.room.c-1")).toBe(true);
    expect(transport.hasSubscription("custom.inbox.staff.42")).toBe(true);
    expect(chat.channel("c-1").presenceChannel()).toBe("custom.room.c-1");
    chat.disconnect();
  });

  it("dispatches custom wire events to eventHandlers with deduplication and prototype safety", () => {
    const client = new ChatomClient({ baseUrl: BASE });
    const transport = new FakeTransport();
    const handled: { type: string; id: string; storeMatched: boolean }[] = [];
    const unknown = vi.fn();
    const chat = new ChatomChat({
      client,
      transport,
      actor: { type: "user", id: "42" },
      onUnknownEvent: unknown,
      eventHandlers: {
        "acme.poll.closed": (event, store) => {
          handled.push({ type: event.type, id: event.id, storeMatched: store === chat.store });
        },
      },
    });

    chat.connect();
    chat.ensureChannelSubscription("c");

    const customEnvelope = {
      ...eventEnvelope("chatom.acme.poll.closed", { id: "evt-1", data: { channel_id: "c", poll_id: "p1" } }),
      type: "acme.poll.closed",
    };
    transport.emit(channelName("c"), "acme.poll.closed", customEnvelope);
    // Duplicate (source, id) must be deduplicated.
    transport.emit(channelName("c"), "acme.poll.closed", customEnvelope);
    expect(handled).toEqual([{ type: "acme.poll.closed", id: "evt-1", storeMatched: true }]);
    expect(unknown).not.toHaveBeenCalled();

    // Prototype keys (e.g. "toString") must never be invoked as handlers.
    const protoEnvelope = {
      ...eventEnvelope("chatom.proto.test", { id: "evt-proto", data: { channel_id: "c" } }),
      type: "toString",
    };
    transport.emit(channelName("c"), "toString", protoEnvelope);
    expect(unknown).toHaveBeenCalledTimes(1);

    // Actor-level custom event without channel_id on user private channel.
    const userEvent = {
      ...eventEnvelope("chatom.acme.poll.closed", { id: "evt-2", data: { poll_id: "p2" } }),
      type: "acme.poll.closed",
    };
    transport.emit("chatom.user.user:42", "acme.poll.closed", userEvent);
    expect(handled).toHaveLength(2);
    expect(handled[1]?.id).toBe("evt-2");
    chat.disconnect();
  });
});


