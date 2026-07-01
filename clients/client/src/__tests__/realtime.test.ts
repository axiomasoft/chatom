import { describe, expect, it } from "vitest";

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
    transport.emit(channelName("c"), "message.created", {
      id: "m1",
      channel_id: "c",
      sender_id: "7",
      type: "regular",
      body: "hi",
    });
    expect(store.messages("c").map((m) => m.id)).toEqual(["m1"]);
  });

  it("message.updated patches an existing message", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "message.created", {
      id: "m1",
      channel_id: "c",
      sender_id: "7",
      type: "regular",
      body: "hi",
    });
    transport.emit(channelName("c"), "message.updated", {
      id: "m1",
      channel_id: "c",
      type: "regular",
      body: "edited",
      edited_at: "2026-06-30T12:00:00+00:00",
    });
    expect(store.messages("c")[0]?.body).toBe("edited");
    expect(store.messages("c")[0]?.edited_at).toBe("2026-06-30T12:00:00+00:00");
  });

  it("message.deleted removes a message", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "message.created", {
      id: "m1", channel_id: "c", sender_id: "7", type: "regular", body: "hi",
    });
    transport.emit(channelName("c"), "message.deleted", {
      id: "m1", channel_id: "c", scope: "everyone",
    });
    expect(store.messages("c")).toHaveLength(0);
  });

  it("reaction.added / reaction.removed adjust the summary", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "message.created", {
      id: "m1", channel_id: "c", sender_id: "7", type: "regular", body: "hi",
    });
    transport.emit(channelName("c"), "reaction.added", {
      message_id: "m1", channel_id: "c", emoji: "👍", user_id: "9",
    });
    expect(store.messages("c")[0]?.reaction_summary).toEqual({ "👍": 1 });
    transport.emit(channelName("c"), "reaction.removed", {
      message_id: "m1", channel_id: "c", emoji: "👍", user_id: "9",
    });
    expect(store.messages("c")[0]?.reaction_summary).toBeNull();
  });

  it("extension.updated updates the message's extensions[] by instanceId", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "message.created", {
      id: "m1", channel_id: "c", sender_id: "7", type: "regular", body: "hi",
    });
    transport.emit(channelName("c"), "extension.updated", {
      message_id: "m1",
      channel_id: "c",
      instance_id: "ext-1",
      type: "test.counter",
      version: 2,
      data: { count: 4 },
      actor_id: "u-anna",
      idempotency_key: "idmp-anna",
    });
    const ext = store
      .messages("c")[0]
      ?.extensions?.find((e) => e.instanceId === "ext-1");
    expect(ext?.data).toEqual({ count: 4 });
    expect(ext?.version).toBe(2);
  });

  it("member.added / member.removed update the roster", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "member.added", {
      channel_id: "c", user_id: "9", role: "moderator",
    });
    expect(store.members("c").find((m) => m.user_id === "9")?.role).toBe("moderator");
    transport.emit(channelName("c"), "member.removed", { channel_id: "c", user_id: "9" });
    expect(store.members("c")).toHaveLength(0);
  });

  it("message.read advances the reader cursor", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "member.added", {
      channel_id: "c", user_id: "9", role: "member",
    });
    transport.emit(channelName("c"), "message.read", {
      channel_id: "c", reader_id: "9", last_read_message_id: "m5",
    });
    expect(store.members("c").find((m) => m.user_id === "9")?.last_read_message_id).toBe("m5");
  });

  it("typing.started / typing.stopped toggle ephemeral typing", () => {
    const { store, transport } = setup();
    transport.emit(channelName("c"), "typing.started", { channel_id: "c", user_id: "9" });
    expect(store.typing("c")).toEqual(["9"]);
    transport.emit(channelName("c"), "typing.stopped", { channel_id: "c", user_id: "9" });
    expect(store.typing("c")).toEqual([]);
  });

  it("dedups repeated message.created events", () => {
    const { store, transport } = setup();
    const payload = { id: "m1", channel_id: "c", sender_id: "7", type: "regular", body: "hi" };
    transport.emit(channelName("c"), "message.created", payload);
    transport.emit(channelName("c"), "message.created", payload);
    expect(store.messages("c")).toHaveLength(1);
  });

  it("ignores malformed/unknown events without throwing", () => {
    const store = new ChatomStore();
    expect(() => applyEvent(store, "c", "message.created", null)).not.toThrow();
    expect(() => applyEvent(store, "c", "message.created", { id: 1 })).not.toThrow();
    expect(() => applyEvent(store, "c", "totally.unknown", { x: 1 })).not.toThrow();
    expect(store.messages("c")).toHaveLength(0);
  });

  it("stops delivering after unsubscribe", () => {
    const { store, transport, unsub } = setup();
    unsub();
    transport.emit(channelName("c"), "message.created", {
      id: "m1", channel_id: "c", sender_id: "7", type: "regular", body: "hi",
    });
    expect(store.messages("c")).toHaveLength(0);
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
