import { eventEnvelope } from "../__tests__/eventEnvelope.js";
import { describe, expect, it } from "vitest";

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

function page(data: Message[], nextCursor: string | null = null) {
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
      reply_count: m.reply_count,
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
        unread_count: 3,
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

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
