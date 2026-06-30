import { describe, expect, it } from "vitest";

import { ChatomClient } from "../client.js";
import { ChatomChat, createChatomChat } from "../chat.js";
import { FakeTransport, channelName } from "../transport.js";
import { makeFetch } from "./helpers.js";
import type { Message } from "../types.js";

const BASE = "https://app.test/api/v1/chatom";

function serverMessage(over: Partial<Message> & Pick<Message, "id">): Message {
  return {
    channel_id: "c",
    sender_id: "42",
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
    updated_at: null,
    extra: null,
    ...over,
  };
}

function page(data: Message[], nextCursor: string | null = null) {
  return {
    data,
    links: { first: null, last: null, prev: null, next: nextCursor },
    meta: { path: "", per_page: 50, next_cursor: nextCursor, prev_cursor: null },
  };
}

describe("ChatomChat — watch + live receive", () => {
  it("loads the first page and receives a live message via the transport", async () => {
    const fake = makeFetch([{ json: page([serverMessage({ id: "m1" })]) }]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, transport, userId: "42" });
    chat.connect();

    const ch = chat.channel("c");
    const { messages } = await ch.watch();
    expect(messages.get().map((m) => m.id)).toEqual(["m1"]);

    // A peer's message arrives over the socket.
    transport.emit(channelName("c"), "message.created", {
      id: "m2", channel_id: "c", sender_id: "99", type: "regular", body: "yo",
    });
    expect(messages.get().map((m) => m.id)).toEqual(["m2", "m1"]);
  });
});

describe("ChatomChat — optimistic send + broadcast dedup", () => {
  it("send shows pending, then dedups when its own broadcast echoes back", async () => {
    const fake = makeFetch([
      { json: page([]) }, // watch: empty history
      { status: 201, json: serverMessage({ id: "server-1", client_message_id: "cmid-1" }) },
    ]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client, transport, userId: "42", generateId: () => "cmid-1" });
    chat.connect();

    const ch = chat.channel("c");
    const { messages } = await ch.watch();

    const handle = ch.send("hello");
    expect(messages.get()).toHaveLength(1);
    expect(messages.get()[0]?._local?.status).toBe("pending");

    // The server's own broadcast arrives carrying client_message_id (dedup).
    transport.emit(channelName("c"), "message.created", {
      id: "server-1",
      channel_id: "c",
      sender_id: "42",
      type: "regular",
      body: "hello",
      client_message_id: "cmid-1",
    });

    await handle.result;

    const list = messages.get();
    expect(list).toHaveLength(1);
    expect(list[0]?.id).toBe("server-1");
    expect(list[0]?._local).toBeUndefined();
  });

  it("throws on send without a user id", () => {
    const fake = makeFetch([]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const chat = createChatomChat({ client, transport: new FakeTransport() });
    expect(() => chat.channel("c").send("x")).toThrow(/user id/);
  });
});

describe("ChatomChat — loadMore cursor paging", () => {
  it("stitches an older page onto the history via the cursor", async () => {
    const fake = makeFetch([
      { json: page([serverMessage({ id: "m3", created_at: "2026-06-30T10:03:00.000Z" })], "CURSOR2") },
      { json: page([
          serverMessage({ id: "m2", created_at: "2026-06-30T10:02:00.000Z" }),
          serverMessage({ id: "m1", created_at: "2026-06-30T10:01:00.000Z" }),
        ], null) },
    ]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const chat = new ChatomChat({ client, transport: new FakeTransport(), userId: "42" });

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
    const secondUrl = new URL(fake.calls[1]!.url);
    expect(secondUrl.searchParams.get("cursor")).toBe("CURSOR2");
  });
});

describe("ChatomChat — reconnect reconcile", () => {
  it("reloads the freshest page on reconnect, recovering messages missed in the gap", async () => {
    const fake = makeFetch([
      { json: page([serverMessage({ id: "m1", created_at: "2026-06-30T10:00:00.000Z" })]) },
      // reconcile fetch after reconnect: m2 was broadcast during the disconnect
      { json: page([
          serverMessage({ id: "m2", created_at: "2026-06-30T10:01:00.000Z" }),
          serverMessage({ id: "m1", created_at: "2026-06-30T10:00:00.000Z" }),
        ]) },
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
  });
});

describe("ChatomChat — channels.watch", () => {
  it("loads the channel list into a signal", async () => {
    const fake = makeFetch([
      { json: {
          data: [
            { id: "a", type: "group", name: "A", frozen: false, member_count: 1, settings: null, extra_data: null, last_message_at: null, archived_at: null, created_at: null, updated_at: null },
          ],
          links: { first: null, last: null, prev: null, next: null },
          meta: { path: "", per_page: 50, next_cursor: null, prev_cursor: null },
        } },
    ]);
    const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
    const chat = new ChatomChat({ client, transport: new FakeTransport() });

    const { channels } = await chat.channels.watch();
    expect(channels.get().map((c) => c.id)).toEqual(["a"]);
  });
});
