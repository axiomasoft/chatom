import { eventEnvelope } from "../__tests__/eventEnvelope.js";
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
      reply_count: 2,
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
      version: 1,
      occurred_at: "2026-09-24T10:00:02Z",
      space: "default",
      actor: { type: "user", id: "7" },
      origin: "human",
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
    expect(message?.reply_count).toBe(2);
    expect(message?.silent).toBe(true);
    expect(message?.revision).toBe(4);
    applyEvent(store, "c", "message.created", eventEnvelope("message.created", {
      type: "chatom.message.created",
      id: "message.created:m1",
      version: 1,
      occurred_at: "2026-09-24T10:00:03Z",
      space: "default",
      actor: { type: "user", id: "7" },
      origin: "human",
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
      reply_count: 0,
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
      version: 1,
      occurred_at: "2026-09-24T10:00:03Z",
      space: "default",
      actor: { type: "user", id: "7" },
      origin: "human",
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
      version: 1,
      occurred_at: "2026-09-24T10:00:04Z",
      space: "default",

      origin: "human",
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
      version: 1,
      occurred_at: "2026-09-24T10:00:05Z",
      space: "default",

      origin: "human",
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
