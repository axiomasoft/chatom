import { describe, expect, it } from "vitest";

import { ChatomStore, type StoredMessage } from "../store.js";
import type { Channel, ChannelMember, Message } from "../types.js";

it("keeps exact partial-read counts separate from absent roster members", () => {
  const store = new ChatomStore();
  store.applyMessageRead("c", { type: "user", id: "7" }, "m9", 3);
  store.applyMessageRead("c", { type: "agent", id: "7" }, "m9", 8);
  expect(store.state.get().unreadCounts?.c).toEqual({ "user:7": 3, "agent:7": 8 });
  store.applyMemberAdded("c", "7", "member");
  store.applyMessageRead("c", "7", "m10");
  expect(store.state.get().unreadCounts?.c?.["user:7"]).toBe(3);
  expect(store.members("c")[0]?.last_read_message_id).toBe("m10");
  store.applyMessageRead("c", "7", undefined, 2);
  expect(store.members("c")[0]?.last_read_message_id).toBe("m10");
  expect(store.state.get().unreadCounts?.c?.["user:7"]).toBe(2);
});

function msg(
  over: Partial<Message> & Pick<Message, "id" | "channel_id">,
): Message {
  return {
    content: null,
    nodes: [],
    position: 0,
    revision: 1,
    viewer_state: null,

    sender: { type: "user", id: "1" },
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
    created_at: "2026-06-30T10:00:00.000Z",
    updated_at: "2026-01-01T00:00:00Z",
    extra: null,
    ...over,
  };
}

function member(
  over: Partial<ChannelMember> & Pick<ChannelMember, "channel_id" | "member">,
): ChannelMember {
  return {
    role: "member",
    notifications: true,
    joined_at: "2026-06-30T09:00:00.000Z",
    left_at: null,
    muted_until: null,
    last_read_at: null,
    last_read_message_id: null,
    ...over,
  };
}

describe("ChatomStore — messages", () => {
  it("dedups by id on repeated upsert and keeps a single ordered entry", () => {
    const store = new ChatomStore();
    store.upsertMessage(msg({ id: "a", channel_id: "c", body: "one" }));
    store.upsertMessage(msg({ id: "a", channel_id: "c", body: "one-edited" }));

    const list = store.messages("c");
    expect(list).toHaveLength(1);
    expect(list[0]?.body).toBe("one-edited");
  });

  it("orders messages newest-first by created_at", () => {
    const store = new ChatomStore();
    store.upsertMessage(
      msg({
        id: "old",
        channel_id: "c",
        created_at: "2026-06-30T10:00:00.000Z",
      }),
    );
    store.upsertMessage(
      msg({
        id: "new",
        channel_id: "c",
        created_at: "2026-06-30T11:00:00.000Z",
      }),
    );

    expect(store.messages("c").map((m) => m.id)).toEqual(["new", "old"]);
  });

  it("merges a page of history without duplicating known ids", () => {
    const store = new ChatomStore();
    store.upsertMessages("c", [
      msg({
        id: "m2",
        channel_id: "c",
        created_at: "2026-06-30T10:02:00.000Z",
      }),
      msg({
        id: "m1",
        channel_id: "c",
        created_at: "2026-06-30T10:01:00.000Z",
      }),
    ]);
    store.upsertMessages("c", [
      msg({
        id: "m2",
        channel_id: "c",
        created_at: "2026-06-30T10:02:00.000Z",
      }),
      msg({
        id: "m0",
        channel_id: "c",
        created_at: "2026-06-30T10:00:00.000Z",
      }),
    ]);

    expect(store.messages("c").map((m) => m.id)).toEqual(["m2", "m1", "m0"]);
  });

  it("keeps live edits when history or a send response arrives late", () => {
    const store = new ChatomStore();
    const stale = msg({ id: "a", channel_id: "c", revision: 1, body: "old" });
    const updated = { ...stale, revision: 2, body: "edited" };
    store.upsertMessage(updated);
    store.upsertMessages("c", [stale, msg({ id: "b", channel_id: "c" })]);
    expect(store.messages("c")).toContainEqual(updated);
    store.reconcileMessage("c", stale);
    expect(store.messages("c")).toContainEqual(updated);
    store.upsertMessage(stale);
    expect(store.messages("c")).toContainEqual(updated);
  });

  it("reuses a message projection across unrelated changes and refreshes it on edits", () => {
    const store = new ChatomStore();
    store.upsertMessage(msg({ id: "a", channel_id: "c", body: "before" }));
    const messages = store.selectMessages("c");
    const initial = messages.get();
    store.setTyping("c", "alice");
    store.upsertMessage(msg({ id: "b", channel_id: "other" }));
    expect(messages.get()).toBe(initial);
    store.upsertMessage(msg({ id: "a", channel_id: "c", body: "after" }));
    expect(messages.get()[0]?.body).toBe("after");
    expect(initial[0]?.body).toBe("before");
    store.removeChannel("c");
    expect(messages.get()).toEqual([]);
  });

  it("applies message.updated edit patch in place", () => {
    const store = new ChatomStore();
    store.upsertMessage(msg({ id: "a", channel_id: "c", body: "before" }));
    store.applyMessageEdited({
      id: "a",
      channel_id: "c",
      type: "regular",
      body: "after",
      edited_at: "2026-06-30T12:00:00.000Z",
    });

    const m = store.messages("c")[0];
    expect(m?.body).toBe("after");
    expect(m?.edited_at).toBe("2026-06-30T12:00:00.000Z");
  });

  it("keeps the latest revision when edits and creates arrive out of order", () => {
    const store = new ChatomStore();
    store.upsertMessage(
      msg({ id: "a", channel_id: "c", revision: 1, body: "first" }),
    );
    store.applyMessageEdited({
      id: "a",
      channel_id: "c",
      type: "regular",
      body: "third",
      edited_at: null,
      revision: 3,
    });
    store.applyMessageEdited({
      id: "a",
      channel_id: "c",
      type: "regular",
      body: "second",
      edited_at: null,
      revision: 2,
    });
    store.mergeMessageNotice("c", {
      id: "a",
      channel_id: "c",
      sender: { type: "user", id: "1" },
      type: "regular",
      body: "first",
      revision: 1,
    });

    expect(store.messages("c")[0]?.body).toBe("third");
    expect(store.messages("c")[0]?.revision).toBe(3);
  });

  it("marks a revision jump for recovery and ignores an older delete", () => {
    const store = new ChatomStore();
    store.upsertMessage(
      msg({ id: "a", channel_id: "c", revision: 1, body: "first" }),
    );
    store.applyMessageEdited({
      id: "a",
      channel_id: "c",
      type: "regular",
      body: "third",
      revision: 3,
    });
    expect(store.recovery("c")).toBe("gap");
    store.removeMessage("c", "a", 2);
    expect(store.messages("c")[0]?.body).toBe("third");
  });

  it("retains HTTP fields omitted from a thin edit", () => {
    const store = new ChatomStore();
    store.upsertMessage(
      msg({ id: "a", channel_id: "c", revision: 1, body: "full" }),
    );
    store.applyMessageEdited({
      id: "a",
      channel_id: "c",
      type: "regular",
      revision: 2,
    });

    expect(store.messages("c")[0]?.body).toBe("full");
    expect(store.messages("c")[0]?.revision).toBe(2);
  });

  it("replaces a channel's message window and preserves deleted identities", () => {
    const store = new ChatomStore();
    store.upsertMessages("c", [
      msg({ id: "stale", channel_id: "c" }),
      msg({ id: "old", channel_id: "c" }),
    ]);
    store.removeMessage("c", "old");
    store.noteChannelPosition("c", 1);
    store.noteChannelPosition("c", 4);
    expect(store.recovery("c")).toBe("gap");

    store.replaceChannelMessages("c", [
      msg({ id: "fresh", channel_id: "c", revision: 2 }),
    ]);

    expect(store.messages("c").map((message) => message.id)).toEqual(["fresh"]);
    expect(store.recovery("c")).toBe("current");
    store.mergeMessageNotice("c", {
      id: "old",
      channel_id: "c",
      sender: { type: "user", id: "1" },
      type: "regular",
      body: "new",
      revision: 3,
    });
    expect(store.messages("c").map((message) => message.id)).not.toContain(
      "old",
    );
  });

  it("removes a message on delete (idempotent)", () => {
    const store = new ChatomStore();
    store.upsertMessage(msg({ id: "a", channel_id: "c" }));
    store.removeMessage("c", "a");
    store.removeMessage("c", "a");
    expect(store.messages("c")).toHaveLength(0);
  });
});

describe("ChatomStore — reactions", () => {
  it("bumps and drops emoji counts on the reaction_summary", () => {
    const store = new ChatomStore();
    store.upsertMessage(msg({ id: "a", channel_id: "c" }));

    store.applyReactionAdded("c", "a", "👍");
    store.applyReactionAdded("c", "a", "👍");
    expect(store.messages("c")[0]?.reaction_summary).toEqual({ "👍": 2 });

    store.applyReactionRemoved("c", "a", "👍");
    expect(store.messages("c")[0]?.reaction_summary).toEqual({ "👍": 1 });

    store.applyReactionRemoved("c", "a", "👍");
    expect(store.messages("c")[0]?.reaction_summary).toBeNull();
  });

  it("ignores reactions for unknown messages", () => {
    const store = new ChatomStore();
    expect(() => { store.applyReactionAdded("c", "ghost", "👍"); }).not.toThrow();
    expect(store.messages("c")).toHaveLength(0);
  });

  it("handles Object.prototype key names as reaction emojis without collision or prototype mutation", () => {
    const store = new ChatomStore();
    store.upsertMessage(msg({ id: "a", channel_id: "c" }));

    for (const emoji of ["constructor", "toString", "valueOf", "__proto__"]) {
      store.applyReactionAdded("c", "a", emoji);
      store.applyReactionAdded("c", "a", emoji);
    }

    const summary = store.messages("c")[0]?.reaction_summary;
    expect(summary).not.toBeNull();
    expect(Object.getPrototypeOf(summary)).toBeNull();
    if (summary !== null && summary !== undefined) {
      expect(Reflect.get(summary, "constructor")).toBe(2);
      expect(Reflect.get(summary, "toString")).toBe(2);
      expect(Reflect.get(summary, "valueOf")).toBe(2);
      expect(Reflect.get(summary, "__proto__")).toBe(2);
    }

    for (const emoji of ["constructor", "toString", "valueOf", "__proto__"]) {
      store.applyReactionRemoved("c", "a", emoji);
      store.applyReactionRemoved("c", "a", emoji);
    }
    expect(store.messages("c")[0]?.reaction_summary).toBeNull();
  });

  it("tallies Object.prototype key names safely in recovery snapshot reactions", () => {
    const store = new ChatomStore();
    store.replaceRecoverySnapshot("c", {
      schema: 1,
      disposition: "replace",
      core_only: false,
      checkpoint: "cp-proto",
      checkpoint_verdict: "fresh",
      high_position: 1,
      history_cursor: null,
      history_continuation: null,
      reason: null,
      removed_members: [],
      replacement: [],
      nodes: [],
      channel: {
        id: "c",
        name: "general",
        type: "group",
        archived_at: null,
        frozen: false,
        member_count: 1,
        last_message_at: null,
        settings: null,
        extra_data: null,
        revision: 1,
        created_at: null,
        updated_at: null,
      },
      messages: [
        {
          id: "m1",
          channel_id: "c",
          position: 1,
          revision: 1,
          visible: true,
          deleted: false,
          sender: { type: "user", id: "u1" },
          type: "regular",
          status: "sent",
          body: "hello",
          content: null,
          silent: false,
          reply_to_id: null,
          parent_id: null,
          client_message_id: null,
          extra_data: null,
          edited_at: null,
          created_at: "2026-01-01T00:00:00Z",
          updated_at: "2026-01-01T00:00:00Z",
        },
      ],
      members: [],
      pins: [],
      reactions: [
        { id: "r1", message_id: "m1", emoji: "constructor", reactor: { type: "user", id: "u1" } },
        { id: "r2", message_id: "m1", emoji: "toString", reactor: { type: "user", id: "u1" } },
        { id: "r3", message_id: "m1", emoji: "valueOf", reactor: { type: "user", id: "u1" } },
        { id: "r4", message_id: "m1", emoji: "__proto__", reactor: { type: "user", id: "u1" } },
        { id: "r5", message_id: "m1", emoji: "__proto__", reactor: { type: "user", id: "u2" } },
      ],
      viewer: { last_read_position: null },
    });

    const summary = store.messages("c")[0]?.reaction_summary;
    expect(summary).not.toBeNull();
    expect(Object.getPrototypeOf(summary)).toBeNull();
    if (summary !== null && summary !== undefined) {
      expect(Reflect.get(summary, "constructor")).toBe(1);
      expect(Reflect.get(summary, "toString")).toBe(1);
      expect(Reflect.get(summary, "valueOf")).toBe(1);
      expect(Reflect.get(summary, "__proto__")).toBe(2);
    }
  });
});

describe("ChatomStore — members & read cursors", () => {
  it("adds and removes members idempotently", () => {
    const store = new ChatomStore();
    store.applyMemberAdded("c", "7", "member");
    store.applyMemberAdded("c", "7", "member");
    expect(store.members("c")).toHaveLength(1);

    store.applyMemberRemoved("c", "7");
    store.applyMemberRemoved("c", "7");
    expect(store.members("c")).toHaveLength(0);
  });

  it("advances a member's watermark on message.read", () => {
    const store = new ChatomStore();
    store.upsertMembers("c", [
      member({
        channel_id: "c",
        member: { type: "user", id: "7" },
      }),
    ]);

    store.applyMessageRead("c", "7", "m9", 0);

    const m = store.members("c").find((x) => x.member.id === "7");
    expect(m?.last_read_message_id).toBe("m9");
    expect(store.state.get().unreadCounts?.c?.["user:7"]).toBe(0);
  });
});

describe("ChatomStore — typing/presence & channels", () => {
  it("tracks ephemeral typing set idempotently", () => {
    const store = new ChatomStore();
    store.setTyping("c", "7");
    store.setTyping("c", "7");
    store.setTyping("c", "9");
    expect([...store.typing("c")].sort()).toEqual(["7", "9"]);

    store.clearTyping("c", "7");
    expect(store.typing("c")).toEqual(["9"]);
  });

  it("upserts channels preserving order and removes channel scope", () => {
    const store = new ChatomStore();
    const ch = (id: string): Channel => ({
      locked_at: null,
      title: null,

      id,
      type: "group",
      name: id,
      frozen: false,
      revision: 1,
      member_count: 0,
      settings: null,
      extra_data: null,
      last_message_at: null,
      archived_at: null,
      created_at: "2026-01-01T00:00:00Z",
      updated_at: "2026-01-01T00:00:00Z",
    });
    store.upsertChannels([ch("a"), ch("b")]);
    expect(store.channels().map((c) => c.id)).toEqual(["a", "b"]);

    store.upsertMessage(msg({ id: "m", channel_id: "a" }));
    store.removeChannel("a");
    expect(store.channels().map((c) => c.id)).toEqual(["b"]);
    expect(store.messages("a")).toHaveLength(0);
  });
});

describe("ChatomStore — selectors", () => {
  it("only notifies a message selector when that channel changes", () => {
    const store = new ChatomStore();
    const sel = store.selectMessages("c");
    let hits = 0;
    sel.subscribe(() => {
      hits += 1;
    });

    store.upsertMessage(msg({ id: "other", channel_id: "OTHER" }));
    expect(hits).toBe(0); // unrelated channel — no wake-up

    store.upsertMessage(msg({ id: "a", channel_id: "c" }));
    expect(hits).toBe(1);
  });
});

describe("ChatomStore — optimistic reconcile", () => {
  it("replaces a pending placeholder with the server twin by client_message_id", () => {
    const store = new ChatomStore();
    const placeholder: StoredMessage = {
      ...msg({
        id: "cmid-1",
        channel_id: "c",
        created_at: "2026-01-01T00:00:00Z",
      }),
      status: "sending",
      client_message_id: "cmid-1",
      _local: { status: "pending", clientMessageId: "cmid-1" },
    };
    store.insertOptimistic(placeholder);
    expect(store.messages("c")[0]?._local?.status).toBe("pending");

    store.reconcileMessage(
      "c",
      msg({ id: "server-1", channel_id: "c", client_message_id: "cmid-1" }),
    );

    const list = store.messages("c");
    expect(list).toHaveLength(1);
    expect(list[0]?.id).toBe("server-1");
    expect(list[0]?._local).toBeUndefined();
  });

  it("is idempotent when the broadcast and the 201 both reconcile", () => {
    const store = new ChatomStore();
    store.insertOptimistic({
      ...msg({
        id: "cmid-2",
        channel_id: "c",
        created_at: "2026-01-01T00:00:00Z",
      }),
      client_message_id: "cmid-2",
      _local: { status: "pending", clientMessageId: "cmid-2" },
    });

    const server = msg({
      id: "server-2",
      channel_id: "c",
      client_message_id: "cmid-2",
    });
    store.reconcileMessage("c", server); // broadcast first
    store.reconcileMessage("c", server); // 201 second

    const list = store.messages("c");
    expect(list).toHaveLength(1);
    expect(list[0]?.id).toBe("server-2");
  });

  it("marks a placeholder failed and keeps it for retry", () => {
    const store = new ChatomStore();
    store.insertOptimistic({
      ...msg({
        id: "cmid-3",
        channel_id: "c",
        created_at: "2026-01-01T00:00:00Z",
      }),
      client_message_id: "cmid-3",
      _local: { status: "pending", clientMessageId: "cmid-3" },
    });
    store.markMessageFailed("c", "cmid-3");
    expect(store.messages("c")[0]?._local?.status).toBe("failed");
  });
});

describe("ChatomStore high-scale batching and windowing", () => {
  it("batches upsertMessages into a single notification and keeps newest-first order on large histories", () => {
    const store = new ChatomStore();
    let notifications = 0;
    const unsubscribe = store.selectMessages("c").subscribe(() => {
      notifications += 1;
    });

    const batch: Message[] = [];
    const baseMs = Date.parse("2026-01-01T00:00:00.000Z");
    for (let i = 0; i < 2000; i += 1) {
      batch.push(
        msg({
          id: `m-${String(i).padStart(4, "0")}`,
          channel_id: "c",
          created_at: new Date(baseMs + i * 1000).toISOString(),
        }),
      );
    }

    store.upsertMessages("c", batch);
    unsubscribe();

    const list = store.messages("c");
    expect(list).toHaveLength(2000);
    expect(list[0]?.id).toBe("m-1999");
    expect(list[1999]?.id).toBe("m-0000");
    expect(notifications).toBe(1);
  });

  it("evicts oldest settled messages beyond maxMessagesPerChannel while preserving pending/failed optimistic rows", () => {
    const store = new ChatomStore(undefined, { maxMessagesPerChannel: 5 });
    store.insertOptimistic({
      ...msg({ id: "opt-1", channel_id: "c", created_at: "2026-01-01T00:00:00.000Z" }),
      client_message_id: "cmid-opt-1",
      _local: { status: "pending", clientMessageId: "cmid-opt-1" },
    });

    const baseMs = Date.parse("2026-02-01T00:00:00.000Z");
    for (let i = 0; i < 8; i += 1) {
      store.upsertMessage(
        msg({
          id: `s-${String(i)}`,
          channel_id: "c",
          created_at: new Date(baseMs + i * 1000).toISOString(),
        }),
      );
    }

    const ids = store.messages("c").map((m) => m.id);
    expect(ids).toContain("opt-1");
    expect(ids).toHaveLength(5);
    expect(ids).toContain("s-7");
    expect(ids).not.toContain("s-0");

    store.trimChannelMessages("c", 3);
    expect(store.messages("c").map((m) => m.id)).toContain("opt-1");
    expect(store.messages("c")).toHaveLength(3);
  });

  it("bounds deleted tombstones and ignores redundant presence updates", () => {
    const store = new ChatomStore();
    for (let i = 0; i < 2050; i += 1) {
      store.removeMessage("c", `del-${String(i)}`);
    }
    // Oldest deleted message tombstone (del-0) was evicted after >2000 tombstones, while latest remains blocked.
    store.upsertMessage(msg({ id: "del-0", channel_id: "c" }));
    store.upsertMessage(msg({ id: "del-2049", channel_id: "c" }));
    expect(store.messages("c").map((m) => m.id)).toEqual(["del-0"]);

    let presenceTicks = 0;
    const unsub = store.selectPresence("c").subscribe(() => {
      presenceTicks += 1;
    });
    store.applyPresenceChange("c", "user:1", true);
    store.applyPresenceChange("c", "user:1", true);
    store.applyPresenceChange("c", "user:2", false);
    unsub();
    expect(presenceTicks).toBe(1);
  });

  it("clears messageIds on replaceChannelMessages(channelId, []) and keeps upsertMessages history pages intact", () => {
    const store = new ChatomStore(undefined, { maxMessagesPerChannel: 3 });
    store.upsertMessage(msg({ id: "m1", channel_id: "c", created_at: "2026-01-01T00:00:01.000Z" }));
    expect(store.messages("c").map((m) => m.id)).toEqual(["m1"]);

    store.replaceChannelMessages("c", []);
    expect(store.state.get().messageIds.c).toEqual([]);
    expect(store.messages("c")).toEqual([]);

    // Paging older history via upsertMessages retains loaded page even past maxMessagesPerChannel.
    const page: Message[] = [];
    for (let i = 0; i < 5; i += 1) {
      page.push(msg({ id: `p-${String(i)}`, channel_id: "c", created_at: `2026-01-01T00:00:0${String(i)}.000Z` }));
    }
    store.upsertMessages("c", page);
    expect(store.messages("c")).toHaveLength(5);

    // Live upsertMessage enforces window cap.
    store.upsertMessage(msg({ id: "live", channel_id: "c", created_at: "2026-01-02T00:00:00.000Z" }));
    expect(store.messages("c")).toHaveLength(3);
  });

  it("preserves channel title/locked_at during recovery, bounds recovery tombstones, and preserves extension version when omitted", () => {
    const seeded: StoredMessage = {
      ...msg({ id: "local-1", channel_id: "c", client_message_id: "cmid-seed" }),
      _local: { status: "pending", clientMessageId: "cmid-seed" },
    };
    const store = new ChatomStore({
      channels: {
        c: {
          id: "c",
          name: "general",
          title: "General Channel",
          type: "group",
          locked_at: "2026-01-01T00:00:00.000Z",
          archived_at: null,
          frozen: false,
          member_count: 1,
          last_message_at: null,
          settings: null,
          extra_data: null,
          revision: 1,
          created_at: "2026-01-01T00:00:00.000Z",
          updated_at: "2026-01-01T00:00:00.000Z",
        },
      },
      channelIds: ["c"],
      messages: { c: { "local-1": seeded } },
      messageIds: { c: ["local-1"] },
      members: {},
      typing: {},
      presence: {},
      cursors: {},
      pins: {},
      viewerReadPositions: {},
      unreadCounts: {},
    });

    const channelsSignal = store.selectChannels();
    const beforeChannels = channelsSignal.get();
    store.reconcileMessage("c", msg({
      id: "srv-1",
      channel_id: "c",
      client_message_id: "cmid-seed",
      nodes: [{ status: "ok", reason: null, type: "chatom.poll", version: 4, instanceId: "p1", fallbackText: null, data: { total: 1 } }],
    }));
    expect(store.messages("c").map((m) => m.id)).toEqual(["srv-1"]);
    // Memoized channel list returns identical array reference across message-only updates.
    expect(channelsSignal.get()).toBe(beforeChannels);

    // Omitting version preserves the existing extension version instead of resetting to 0.
    store.applyExtensionUpdated({ channelId: "c", messageId: "srv-1", instanceId: "p1", data: { total: 2 } });
    expect(store.messages("c")[0]?.nodes[0]?.version).toBe(4);
    expect(store.messages("c")[0]?.nodes[0]?.data).toEqual({ total: 2 });

    store.replaceRecoverySnapshot("c", {
      schema: 1,
      disposition: "replace",
      core_only: false,
      checkpoint: "cp-1",
      checkpoint_verdict: "fresh",
      high_position: 10,
      history_cursor: null,
      history_continuation: null,
      reason: null,
      removed_members: [],
      replacement: [],
      nodes: [],
      channel: {
        id: "c",
        name: "general",
        type: "group",
        archived_at: null,
        frozen: false,
        member_count: 2,
        last_message_at: null,
        settings: null,
        extra_data: null,
        revision: 2,
        created_at: null,
        updated_at: null,
      },
      messages: Array.from({ length: 2050 }, (_, idx) => ({
        id: `tomb-${String(idx)}`,
        channel_id: "c",
        position: idx + 1,
        revision: 1,
        visible: false,
        deleted: true,
        sender: null,
        type: null,
        status: "sent" as const,
        body: null,
        content: null,
        silent: null,
        reply_to_id: null,
        parent_id: null,
        client_message_id: null,
        extra_data: null,
        edited_at: null,
        created_at: null,
        updated_at: null,
      })),
      members: [],
      pins: [],
      reactions: [],
      viewer: { last_read_position: null },
    });

    expect(store.channel("c")?.title).toBe("General Channel");
    expect(store.channel("c")?.locked_at).toBe("2026-01-01T00:00:00.000Z");

    // Oldest recovery tombstone evicted past cap while newest stays blocked.
    store.upsertMessage(msg({ id: "tomb-0", channel_id: "c" }));
    store.upsertMessage(msg({ id: "tomb-2049", channel_id: "c" }));
    expect(store.messages("c").map((m) => m.id)).toEqual(["tomb-0"]);

    // removeChannel clears position, recovery state, and channel tombstones.
    store.requireRecovery("c");
    store.removeChannel("c");
    expect(store.recovery("c")).toBe("current");
    expect(store.noteChannelPosition("c", 5)).toBe("current");
    store.upsertMessage(msg({ id: "tomb-2049", channel_id: "c" }));
    expect(store.messages("c").map((m) => m.id)).toEqual(["tomb-2049"]);
  });

  it("merges older, newer, interleaved, ascending, tied, pending, and replace batches in exact newest-first order", () => {
    const store = new ChatomStore();

    // Equal timestamps tie-break by id descending; pending (created_at: null) sorts at front.
    store.insertOptimistic({
      ...msg({ id: "pend-a", channel_id: "c" }),
      created_at: null,
      client_message_id: "pend-a",
      _local: { status: "pending", clientMessageId: "pend-a" },
    });
    store.insertOptimistic({
      ...msg({ id: "pend-b", channel_id: "c" }),
      created_at: null,
      client_message_id: "pend-b",
      _local: { status: "pending", clientMessageId: "pend-b" },
    });
    store.upsertMessages("c", [
      msg({ id: "t-a", channel_id: "c", created_at: "2026-03-01T12:00:00.000Z" }),
      msg({ id: "t-c", channel_id: "c", created_at: "2026-03-01T12:00:00.000Z" }),
      msg({ id: "t-b", channel_id: "c", created_at: "2026-03-01T12:00:00.000Z" }),
    ]);
    expect(store.messages("c").map((m) => m.id)).toEqual([
      "pend-b",
      "pend-a",
      "t-c",
      "t-b",
      "t-a",
    ]);

    // Strictly older batch (loadMore fast-path) appends cleanly at tail.
    store.upsertMessages("c", [
      msg({ id: "old-1", channel_id: "c", created_at: "2026-03-01T10:00:00.000Z" }),
      msg({ id: "old-2", channel_id: "c", created_at: "2026-03-01T11:00:00.000Z" }),
    ]);
    expect(store.messages("c").map((m) => m.id)).toEqual([
      "pend-b",
      "pend-a",
      "t-c",
      "t-b",
      "t-a",
      "old-2",
      "old-1",
    ]);

    // Interleaved batch + duplicate id with higher revision + stale lower revision ignored.
    const beforeIdsRef = store.state.get().messageIds.c;
    store.upsertMessages("c", [
      msg({ id: "t-b", channel_id: "c", body: "stale", revision: 0, created_at: "2026-03-01T12:00:00.000Z" }),
      msg({ id: "t-c", channel_id: "c", body: "edited", revision: 2, created_at: "2026-03-01T12:00:00.000Z" }),
    ]);
    // Existing-only update keeps the exact messageIds array reference untouched.
    expect(store.state.get().messageIds.c).toBe(beforeIdsRef);
    expect(store.messages("c").find((m) => m.id === "t-b")?.body).toBe("x");
    expect(store.messages("c").find((m) => m.id === "t-c")?.body).toBe("edited");

    store.upsertMessages("c", [
      msg({ id: "mid-1", channel_id: "c", created_at: "2026-03-01T10:30:00.000Z" }),
      msg({ id: "new-1", channel_id: "c", created_at: "2026-03-01T13:00:00.000Z" }),
      msg({ id: "mid-2", channel_id: "c", created_at: "2026-03-01T11:30:00.000Z" }),
      msg({ id: "mid-2", channel_id: "c", body: "deduped", revision: 2, created_at: "2026-03-01T11:30:00.000Z" }),
    ]);
    expect(store.messages("c").map((m) => m.id)).toEqual([
      "pend-b",
      "pend-a",
      "new-1",
      "t-c",
      "t-b",
      "t-a",
      "mid-2",
      "old-2",
      "mid-1",
      "old-1",
    ]);
    expect(store.messages("c").find((m) => m.id === "mid-2")?.body).toBe("deduped");

    // Strictly newer batch prepends cleanly when no pending messages sit at front.
    store.replaceChannelMessages("c", [
      msg({ id: "base-1", channel_id: "c", created_at: "2026-03-01T08:00:00.000Z" }),
      msg({ id: "base-2", channel_id: "c", created_at: "2026-03-01T09:00:00.000Z" }),
    ]);
    store.upsertMessages("c", [
      msg({ id: "head-1", channel_id: "c", created_at: "2026-03-01T10:00:00.000Z" }),
      msg({ id: "head-2", channel_id: "c", created_at: "2026-03-01T11:00:00.000Z" }),
    ]);
    expect(store.messages("c").map((m) => m.id)).toEqual(["head-2", "head-1", "base-2", "base-1"]);
  });

  it("merges N=2000 existing messages with M=200 interleaved messages accurately and quickly", () => {
    const store = new ChatomStore();
    const baseMs = Date.parse("2026-01-01T00:00:00.000Z");

    // Seed 2000 even-second messages in ascending order.
    const initial: Message[] = [];
    for (let i = 0; i < 2000; i += 1) {
      initial.push(
        msg({
          id: `e-${String(i).padStart(4, "0")}`,
          channel_id: "c",
          created_at: new Date(baseMs + i * 2000).toISOString(),
        }),
      );
    }
    store.upsertMessages("c", initial);

    // Interleave 200 odd-second messages scattered across the entire window.
    const interleaved: Message[] = [];
    for (let i = 0; i < 200; i += 1) {
      const slot = i * 10;
      interleaved.push(
        msg({
          id: `o-${String(i).padStart(4, "0")}`,
          channel_id: "c",
          created_at: new Date(baseMs + slot * 2000 + 1000).toISOString(),
        }),
      );
    }

    const start = performance.now();
    store.upsertMessages("c", interleaved);
    const elapsedMs = performance.now() - start;

    const merged = store.messages("c");
    expect(merged).toHaveLength(2200);
    for (let i = 1; i < merged.length; i += 1) {
      const prevTs = Date.parse(merged[i - 1]?.created_at ?? "");
      const curTs = Date.parse(merged[i]?.created_at ?? "");
      expect(prevTs).toBeGreaterThanOrEqual(curTs);
    }
    expect(elapsedMs).toBeLessThan(250);
  });
});
