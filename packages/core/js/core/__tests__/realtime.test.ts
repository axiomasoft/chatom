import { eventEnvelope } from "../__tests__/eventEnvelope.js";
import { describe, expect, it, vi } from "vitest";

import { ChatomStore } from "../store.js";
import { applyEvent, bindChannelRealtime } from "../realtime.js";
import { FakeTransport, channelName } from "../transport.js";

describe("realtime → store (each event maps to a mutation)", () => {
  function setup() {
    const store = new ChatomStore();
    const transport = new FakeTransport();
    const unsub = bindChannelRealtime(store, transport, "c");
    return { store, transport, unsub };
  }

  it("message.created inserts a message", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      id: "m1",
      channel_id: "c",
      sender: { type: "user", id: "7" },
      type: "regular",
      body: "hi",
    }));
    expect(store.messages("c").map((m) => m.id)).toEqual(["m1"]);
  });

  it("message.updated patches an existing message", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      id: "m1",
      channel_id: "c",
      sender: { type: "user", id: "7" },
      type: "regular",
      body: "hi",
    }));
    transport.emit(channelName("c"), "message.updated", eventEnvelope("message.updated", {
      id: "m1",
      channel_id: "c",
      type: "regular",
      body: "edited",
      edited_at: "2026-06-30T12:00:00+00:00",
    }));
    expect(store.messages("c")[0]?.body).toBe("edited");
    expect(store.messages("c")[0]?.edited_at).toBe("2026-06-30T12:00:00+00:00");
  });

  it("a thin message.updated envelope keeps the existing body", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      id: "m1",
      channel_id: "c",
      sender: { type: "user", id: "7" },
      type: "regular",
      body: "full",
    }));
    transport.emit(channelName("c"), "message.updated", eventEnvelope("message.updated", {
      type: "chatom.message.updated",
      id: "message.updated:m1:2",
      version: 1,
      chatomrevision: 2,
      data: { id: "m1", channel_id: "c", type: "regular" },
    }));

    expect(store.messages("c")[0]?.body).toBe("full");
    expect(store.messages("c")[0]?.revision).toBe(2);
  });

  it("message.deleted removes a message", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      id: "m1",
      channel_id: "c",
      sender: { type: "user", id: "7" },
      type: "regular",
      body: "hi",
    }));
    transport.emit(channelName("c"), "message.deleted", eventEnvelope("message.deleted", {
      id: "m1",
      channel_id: "c",
      scope: "everyone",
    }));
    expect(store.messages("c")).toHaveLength(0);
  });

  it("message.hidden withdraws a message and message.restored asks for an authoritative read", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      id: "m1",
      channel_id: "c",
      sender: { type: "user", id: "7" },
      type: "regular",
      body: "hi",
    }));
    transport.emit(channelName("c"), "message.hidden", eventEnvelope("message.hidden", {
      id: "m1",
      channel_id: "c",
      status: "hidden",
    }));
    expect(store.messages("c")).toHaveLength(0);
    expect(store.recovery("c")).toBe("current");
    transport.emit(channelName("c"), "message.restored", eventEnvelope("message.restored", {
      id: "m1",
      channel_id: "c",
      status: "sent",
    }));
    expect(store.recovery("c")).toBe("gap");
  });

  it("reports a hide or restore fact without ids as malformed and keeps the stream", () => {
    const store = new ChatomStore();
    const notices: string[] = [];
    applyEvent(store, "c", "message.hidden", eventEnvelope("message.hidden", { id: "m1", channel_id: "c" }), (event) => notices.push(event));
    applyEvent(store, "c", "message.restored", eventEnvelope("message.restored", { channel_id: "c", status: "sent" }), (event) => notices.push(event));
    expect(notices).toEqual(["malformed", "malformed"]);
  });

  it("reaction.added / reaction.removed adjust the summary", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      id: "m1",
      channel_id: "c",
      sender: { type: "user", id: "7" },
      type: "regular",
      body: "hi",
    }));
    transport.emit(channelName("c"), "reaction.added", eventEnvelope("reaction.added", {
      message_id: "m1",
      channel_id: "c",
      emoji: "👍",
      reactor: { type: "user", id: "9" },
    }));
    expect(store.messages("c")[0]?.reaction_summary).toEqual({ "👍": 1 });
    transport.emit(channelName("c"), "reaction.removed", eventEnvelope("reaction.removed", {
      message_id: "m1",
      channel_id: "c",
      emoji: "👍",
      reactor: { type: "user", id: "9" },
    }));
    expect(store.messages("c")[0]?.reaction_summary).toBeNull();
  });

  it("extension.updated updates the message's nodes[] by instanceId", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      id: "m1",
      channel_id: "c",
      sender: { type: "user", id: "7" },
      type: "regular",
      body: "hi",
    }));
    transport.emit(channelName("c"), "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m1",
      channel_id: "c",
      instance_id: "ext-1",
      type: "test.counter",
      version: 2,
      data: { count: 4 },
      actor: { type: "user", id: "u-anna" },
      idempotency_key: "idmp-anna",
    }));
    const ext = store
      .messages("c")[0]
      ?.nodes.find((e) => e.instanceId === "ext-1");
    expect(ext?.data).toEqual({ count: 4 });
    expect(ext?.version).toBe(2);
  });

  it("member.added / member.removed update the roster", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "member.added", eventEnvelope("member.added", {
      channel_id: "c",
      member: { type: "user", id: "9" },
      role: "moderator",
    }));
    expect(store.members("c").find((m) => m.member.id === "9")?.role).toBe(
      "moderator",
    );
    transport.emit(channelName("c"), "member.removed", eventEnvelope("member.removed", {
      channel_id: "c",
      member: { type: "user", id: "9" },
    }));
    expect(store.members("c")).toHaveLength(0);
  });

  it("message.read advances the reader cursor", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "member.added", eventEnvelope("member.added", {
      channel_id: "c",
      member: { type: "user", id: "9" },
      role: "member",
    }));
    transport.emit(channelName("c"), "message.read", eventEnvelope("message.read", {
      channel_id: "c",
      reader: { type: "user", id: "9" },
      last_read_message_id: "m5",
    }));
    expect(
      store.members("c").find((m) => m.member.id === "9")?.last_read_message_id,
    ).toBe("m5");
  });

  it("typing.started / typing.stopped toggle ephemeral typing", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "typing.started", eventEnvelope("typing.started", {
      channel_id: "c",
      actor: { type: "user", id: "9" },
      ttl_seconds: 3,
    }));
    expect(store.typing("c")).toEqual(["user:9"]);
    transport.emit(channelName("c"), "typing.stopped", eventEnvelope("typing.stopped", {
      channel_id: "c",
      actor: { type: "user", id: "9" },
    }));
    expect(store.typing("c")).toEqual([]);
  });

  it("keeps HTTP fields when a late thin message.created arrives", () => {
    const store = new ChatomStore();
    store.upsertMessage({
      content: null,
      nodes: [],
      position: 0,
      viewer_state: null,

      id: "m1",
      channel_id: "c",
      sender: { type: "user", id: "7" },
      type: "regular",
      status: "sent",
      revision: 4,
      body: "full",
      silent: true,
      reply_to_id: null,
      parent_id: null,
      reaction_summary: { "👍": 1 },
      client_message_id: "opt-1",
      extra_data: null,
      edited_at: null,
      created_at: "2026-09-24T10:00:00Z",
      updated_at: "2026-09-24T10:00:01Z",
      extra: null,
    });
    applyEvent(store, "c", "message.created", eventEnvelope("message.created", {
      type: "chatom.message.created",
      id: "message.created:m1",
      time: "2026-09-24T10:00:02Z",
      chatomspace: "default",
      chatomactor: "user:7",
      chatomorigin: "human",
      chatomrevision: 2,
      chatomposition: 1,
      data: {
        id: "m1",
        channel_id: "c",
        sender: { type: "user", id: "7" },
        type: "regular",
        body: "full",
      },
    }));
    const message = store.messages("c")[0];
    expect(message?.created_at).toBe("2026-09-24T10:00:00Z");
    expect(message?.silent).toBe(true);
    expect(message?.revision).toBe(4);
    applyEvent(store, "c", "message.created", eventEnvelope("message.created", {
      type: "chatom.message.created",
      id: "message.created:m1",
      time: "2026-09-24T10:00:03Z",
      chatomspace: "default",
      chatomactor: "user:7",
      chatomorigin: "human",
      data: {
        id: "m1",
        channel_id: "c",
        sender: { type: "user", id: "7" },
        type: "regular",
        body: "again",
      },
    }));
    expect(store.messages("c")[0]?.body).toBe("full");
  });

  it("marks a channel-position gap and refuses a stale update after delete", () => {
    const store = new ChatomStore();
    store.upsertMessage({
      content: null,
      nodes: [],
      position: 0,
      revision: 1,
      viewer_state: null,

      id: "m1",
      channel_id: "c",
      sender: { type: "user", id: "7" },
      type: "regular",
      status: "sent",
      body: "x",
      silent: false,
      reply_to_id: null,
      parent_id: null,
      reaction_summary: null,
      client_message_id: null,
      extra_data: null,
      edited_at: null,
      created_at: "2026-09-24T10:00:00Z",
      updated_at: "2026-01-01T00:00:00Z",
      extra: null,
    });
    applyEvent(store, "c", "message.created", eventEnvelope("message.created", {
      type: "chatom.message.created",
      id: "message.created:m0",
      time: "2026-09-24T10:00:03Z",
      chatomspace: "default",
      chatomactor: "user:7",
      chatomorigin: "human",
      chatomposition: 1,
      data: {
        id: "m0",
        channel_id: "c",
        sender: { type: "user", id: "7" },
        type: "regular",
        body: "older",
      },
    }));
    applyEvent(store, "c", "message.deleted", eventEnvelope("message.deleted", {
      type: "chatom.message.deleted",
      id: "message.deleted:m1",
      time: "2026-09-24T10:00:04Z",
      chatomspace: "default",

      chatomorigin: "human",
      chatomposition: 4,
      data: { id: "m1", channel_id: "c", scope: "everyone" },
    }));
    expect(store.messages("c").some((message) => message.id === "m1")).toBe(
      false,
    );
    expect(store.recovery("c")).toBe("gap");
    applyEvent(store, "c", "message.updated", eventEnvelope("message.updated", {
      type: "chatom.message.updated",
      id: "message.updated:m1:5",
      time: "2026-09-24T10:00:05Z",
      chatomspace: "default",

      chatomorigin: "human",
      data: {
        id: "m1",
        channel_id: "c",
        type: "regular",
        body: "back",
        edited_at: null,
      },
    }));
    expect(store.messages("c").some((message) => message.id === "m1")).toBe(
      false,
    );
  });

  it("dedups repeated message.created events", () => {
    const { store, transport } = setup();
    const payload = {
      id: "m1",
      channel_id: "c",
      sender: { type: "user", id: "7" },
      type: "regular",
      body: "hi",
    };
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", payload));
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", payload));
    expect(store.messages("c")).toHaveLength(1);
  });

  it("ignores malformed/unknown events without throwing", () => {
    const store = new ChatomStore();
    expect(() => { applyEvent(store, "c", "message.created", null); }).not.toThrow();
    expect(() => { applyEvent(store, "c", "message.created", eventEnvelope("message.created", { id: 1 })); },
    ).not.toThrow();
    expect(() => { applyEvent(store, "c", "totally.unknown", eventEnvelope("totally.unknown", { x: 1 })); },
    ).not.toThrow();
    expect(store.messages("c")).toHaveLength(0);
  });

  it("stops delivering after unsubscribe", () => {
    const { store, transport, unsub } = setup();
    unsub();
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      id: "m1",
      channel_id: "c",
      sender: { type: "user", id: "7" },
      type: "regular",
      body: "hi",
    }));
    expect(store.messages("c")).toHaveLength(0);
  });
});

describe("realtime boundary validation", () => {
  it.each([
    ["presence.changed", { actor: { type: "user", id: "9" }, online: "yes" }],
    ["extension.updated", { message_id: "m1", channel_id: "c", instance_id: "ext", type: "counter", data: [] }],
    ["extension.updated", { message_id: "m1", channel_id: "c", instance_id: "ext", type: "counter", version: -1 }],
    ["viewer.read", { channel_id: "c", reader: { type: "user", id: "9" }, unread_count: "zero" }],
    ["typing.started", { channel_id: "c", actor: { type: "user", id: "" }, ttl_seconds: 3 }],
    ["typing.started", { channel_id: "c", actor: { type: "user", id: "9" }, ttl_seconds: Number.NaN }],
    ["viewer.extension_state", { message_id: "m1", instance_id: "ext", viewer_state: null }],
  ])("rejects malformed %s data without mutating state", (type, data) => {
    const store = new ChatomStore();
    const before = store.snapshot();
    const notice = vi.fn();
    const envelope = eventEnvelope(type, data);
    applyEvent(store, "c", type, envelope, notice);
    expect(notice).toHaveBeenCalledWith("malformed", envelope);
    expect(store.snapshot()).toBe(before);
  });

  it("does not let a throwing diagnostic prevent delivery of the next valid frame", () => {
    const store = new ChatomStore();
    const transport = new FakeTransport();
    const notice = vi.fn(() => { throw new Error("diagnostic failed"); });
    bindChannelRealtime(store, transport, "c", notice);
    const malformed = eventEnvelope("message.created", { id: "bad", channel_id: "c", sender: { type: "user", id: "7" }, type: "regular", body: 7 });
    expect(() => { transport.emit(channelName("c"), "message.created", malformed); }).not.toThrow();
    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", { id: "good", channel_id: "c", sender: { type: "user", id: "7" }, type: "new-kind", body: null, client_message_id: null }));
    expect(notice).toHaveBeenCalledOnce();
    expect(store.messages("c")[0]).toMatchObject({ id: "good", body: null, type: "regular" });
  });

  it("rejects frames for another channel before updating positions or dedup state", () => {
    const store = new ChatomStore();
    const notice = vi.fn();
    const envelope = eventEnvelope("message.created", { id: "same", data: { id: "m1", channel_id: "other", sender: { type: "user", id: "7" }, type: "regular" }, chatomposition: 5 });
    const before = store.snapshot();
    applyEvent(store, "c", "message.created", envelope, notice);
    expect(store.snapshot()).toBe(before);
    applyEvent(store, "other", "message.created", envelope);
    expect(store.messages("other").map((message) => message.id)).toEqual(["m1"]);
  });

  it("updates typed presence and exact viewer counts while thin facts require recovery", () => {
    const store = new ChatomStore();
    applyEvent(store, "c", "presence.changed", eventEnvelope("presence.changed", { actor: { type: "agent", id: "bot" }, online: true }));
    expect(store.presence("c")).toEqual(["agent:bot"]);
    applyEvent(store, "c", "presence.changed", eventEnvelope("presence.changed", { actor: { type: "agent", id: "bot" }, online: false }));
    expect(store.presence("c")).toEqual([]);
    applyEvent(store, "c", "member.role_changed", eventEnvelope("member.role_changed", { channel_id: "c", member: { type: "agent", id: "bot" }, role: "new-role" }));
    expect(store.members("c")[0]?.role).toBe("member");
    applyEvent(store, "c", "viewer.read", eventEnvelope("viewer.read", { channel_id: "c", reader: { type: "agent", id: "bot" }, last_read_message_id: null, unread_count: 4 }));
    expect(store.snapshot().unreadCounts?.c?.["agent:bot"]).toBe(4);
    for (const type of ["channel.created", "channel.updated", "channel.archived", "message.pinned", "message.unpinned"]) {
      applyEvent(store, "c", type, eventEnvelope(type, { channel_id: "c", message_id: "m1" }));
    }
    applyEvent(store, "c", "viewer.extension_state", eventEnvelope("viewer.extension_state", { message_id: "m1", instance_id: "ext", viewer_state: {} }));
    expect(store.recovery("c")).toBe("gap");
  });
});

describe("FakeTransport — connection state & reconnect", () => {
  it("fires onReconnect only on a re-open after a prior open", () => {
    const transport = new FakeTransport();
    let reconnects = 0;
    transport.onReconnect(() => {
      reconnects += 1;
    });

    transport.connect(); // first open — not a reconnect
    expect(reconnects).toBe(0);

    transport.drop();
    transport.restore(); // re-open — a reconnect
    expect(reconnects).toBe(1);
  });

  it("reports state transitions", () => {
    const transport = new FakeTransport();
    const states: string[] = [];
    transport.onStateChange((s) => states.push(s));
    transport.connect();
    transport.drop();
    transport.restore();
    expect(states).toEqual(["open", "closed", "connecting", "open"]);
  });
});

describe("typing expiry is isolated per store", () => {
  it("does not let another chat cancel an actor's expiry", () => {
    vi.useFakeTimers();
    try {
      const first = new ChatomStore();
      const second = new ChatomStore();
      const typing = eventEnvelope("typing.started", { channel_id: "c", actor: { type: "user", id: "42" }, ttl_seconds: 5 });
      applyEvent(first, "c", "typing.started", typing);
      vi.advanceTimersByTime(1000);
      applyEvent(second, "c", "typing.started", typing);
      vi.advanceTimersByTime(4000);
      expect(first.typing("c")).toEqual([]);
      expect(second.typing("c")).toEqual(["user:42"]);
      vi.advanceTimersByTime(1000);
      expect(second.typing("c")).toEqual([]);
    } finally {
      vi.useRealTimers();
    }
  });
});


describe("presence snapshots", () => {
  it("keeps a new read subscribed after an old read is cancelled and then fails", async () => {
    const store = new ChatomStore();
    let rejectOld!: (error: Error) => void;
    const old = new Promise<string[]>((_resolve, reject) => { rejectOld = reject; });
    const cancelOld = store.seedPresence("c", old);
    cancelOld();
    let resolve!: (ids: string[]) => void;
    const current = new Promise<string[]>((done) => { resolve = done; });
    store.seedPresence("c", current);
    rejectOld(new Error("late network failure"));
    await Promise.resolve();
    await Promise.resolve();
    cancelOld();
    applyEvent(store, "c", "presence.changed", eventEnvelope("presence.changed", { actor: { type: "user", id: "new" }, online: true }));
    resolve(["user:existing"]);
    await current;
    expect([...store.presence("c")].sort()).toEqual(["user:existing", "user:new"]);
  });

  it("keeps an explicit full replacement when an older seed resolves", async () => {
    const store = new ChatomStore();
    let resolve!: (ids: string[]) => void;
    const read = new Promise<string[]>((done) => { resolve = done; });
    store.seedPresence("c", read);
    store.setPresence("c", []);
    resolve(["user:stale"]);
    await read;
    expect(store.presence("c")).toEqual([]);
  });

  it("does not restore presence after the channel was cleared", async () => {
    const store = new ChatomStore();
    let resolve!: (ids: string[]) => void;
    const read = new Promise<string[]>((done) => { resolve = done; });
    store.seedPresence("c", read);
    store.removeChannel("c");
    resolve(["user:old"]);
    await read;
    expect(store.presence("c")).toEqual([]);
  });

  it("keeps live actors when the seed fails and applies the last transition per actor", async () => {
    const store = new ChatomStore();
    store.seedPresence("c", Promise.reject(new Error("offline")));
    applyEvent(store, "c", "presence.changed", eventEnvelope("presence.changed", { actor: { type: "user", id: "live" }, online: true }));
    await Promise.resolve();
    await Promise.resolve();
    expect(store.presence("c")).toEqual(["user:live"]);
    let resolve!: (ids: string[]) => void;
    const read = new Promise<string[]>((done) => { resolve = done; });
    store.seedPresence("c", read);
    applyEvent(store, "c", "presence.changed", eventEnvelope("presence.changed", { actor: { type: "user", id: "flip" }, online: true }));
    applyEvent(store, "c", "presence.changed", eventEnvelope("presence.changed", { actor: { type: "user", id: "flip" }, online: false }));
    resolve(["user:flip", "user:existing"]);
    await read;
    expect(store.presence("c")).toEqual(["user:existing"]);
  });
});
