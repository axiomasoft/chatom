/**
 * In-memory mock backend for the playground (U4a) — no network, no WebSocket.
 *
 * It wires a `ChatomChat` on:
 *   - an injectable **fake `fetch`** that serves seed data and handles sends by
 *     routing on (method, path) against the real `api/v1/chatom` REST contract;
 *   - a **`FakeTransport`** the UI subscribes to, so we can push live
 *     `message.created` events (a timer + a "simulate incoming" button).
 *
 * The acting user is `me`, so the user's own sends land on the right. The fake
 * fetch and the transport share the same `db`, so a simulated incoming message
 * is also retrievable on a later history load (state stays consistent).
 */

import {
  ChatomChat,
  ChatomClient,
  FakeTransport,
  channelName,
  type Channel,
  type FetchLike,
  type Message,
} from "@chatom/client";

/** The acting user. Their messages render on the right. */
export const ME = "u-me";

interface Peer {
  id: string;
  name: string;
}

const PEERS: Peer[] = [
  { id: "u-anna", name: "Anna Schmidt" },
  { id: "u-ben", name: "Ben Carter" },
  { id: "u-chloe", name: "Chloé Martin" },
  { id: "u-dmitry", name: "Dmitry V." },
];

export const DISPLAY_NAMES: Record<string, string> = {
  [ME]: "You",
  ...Object.fromEntries(PEERS.map((p) => [p.id, p.name])),
};

/** Monotonic-ish id helper (ULID-ish ordering is fine for the demo). */
let seq = 0;
function id(prefix: string): string {
  seq += 1;
  return `${prefix}-${Date.now().toString(36)}-${seq.toString(36)}`;
}

function isoMinutesAgo(minutes: number): string {
  return new Date(Date.now() - minutes * 60_000).toISOString();
}

function emptyMessage(over: Partial<Message> & Pick<Message, "id" | "channel_id" | "sender_id">): Message {
  return {
    type: "regular",
    status: "sent",
    body: "",
    silent: false,
    reply_to_id: null,
    parent_id: null,
    reply_count: 0,
    reaction_summary: null,
    client_message_id: null,
    extra_data: null,
    edited_at: null,
    created_at: isoMinutesAgo(0),
    updated_at: null,
    extra: null,
    ...over,
  };
}

interface ChannelSeed {
  name: string;
  members: string[];
  unread: number;
  lines: Array<{ from: string; body: string; minutesAgo: number; reactions?: Record<string, number> }>;
}

const SEEDS: ChannelSeed[] = [
  {
    name: "Design crew",
    members: [ME, "u-anna", "u-ben", "u-chloe"],
    unread: 2,
    lines: [
      { from: "u-anna", body: "Morning! Pushed the new token palette to the branch.", minutesAgo: 240 },
      { from: "u-ben", body: "Nice — the dark theme finally looks right 🌙", minutesAgo: 232, reactions: { "👍": 2 } },
      { from: ME, body: "Agreed, the slate ramp reads much cleaner now.", minutesAgo: 228 },
      { from: ME, body: "I'll wire the runtime toggle into the header.", minutesAgo: 227 },
      { from: "u-chloe", body: "Can we bump the bubble radius a touch? Feels boxy on mobile.", minutesAgo: 200 },
      { from: "u-anna", body: "Sure, 16px → already in the lg token.", minutesAgo: 30 },
      { from: "u-ben", body: "Shipping a preview build now, take a look 👀", minutesAgo: 6 },
    ],
  },
  {
    name: "Ben Carter",
    members: [ME, "u-ben"],
    unread: 0,
    lines: [
      { from: "u-ben", body: "Are you around for a quick sync at 3?", minutesAgo: 1440 },
      { from: ME, body: "Yep, ping me here.", minutesAgo: 1438 },
      { from: "u-ben", body: "👍", minutesAgo: 1437 },
      { from: "u-ben", body: "Actually — moved it to 3:30, hope that's ok.", minutesAgo: 90 },
      { from: ME, body: "Works for me.", minutesAgo: 85 },
    ],
  },
  {
    name: "Release ops",
    members: [ME, "u-anna", "u-dmitry"],
    unread: 5,
    lines: [
      { from: "u-dmitry", body: "v0.4 RC is tagged. Running the smoke suite.", minutesAgo: 60 },
      { from: "u-dmitry", body: "Playground build is green ✅", minutesAgo: 58, reactions: { "🎉": 3 } },
      { from: "u-anna", body: "Token CSS is emitting both style.css and theme.css now.", minutesAgo: 40 },
      { from: "u-dmitry", body: "Confirmed. Cascade layers in the right order.", minutesAgo: 12 },
      { from: "u-dmitry", body: "Anyone want to take the changelog?", minutesAgo: 4 },
    ],
  },
  {
    name: "Watercooler",
    members: [ME, "u-anna", "u-ben", "u-chloe", "u-dmitry"],
    unread: 0,
    lines: [
      { from: "u-chloe", body: "Coffee machine is fixed, crisis averted ☕", minutesAgo: 300 },
      { from: "u-ben", body: "A true hero among us.", minutesAgo: 295 },
    ],
  },
];

interface ChannelRow {
  channel: Channel;
  messages: Message[]; // oldest-first internally; served newest-first
}

/** The in-memory database the fake fetch + transport both read/write. */
class MockDb {
  readonly channels: ChannelRow[] = [];
  /** unread per channel for `me`, surfaced via the member roster. */
  private readonly unread = new Map<string, number>();
  private readonly memberIds = new Map<string, string[]>();

  constructor() {
    for (const seed of SEEDS) {
      const channelId = id("ch");
      const messages: Message[] = seed.lines.map((line) =>
        emptyMessage({
          id: id("m"),
          channel_id: channelId,
          sender_id: line.from,
          body: line.body,
          created_at: isoMinutesAgo(line.minutesAgo),
          ...(line.reactions ? { reaction_summary: line.reactions } : {}),
        }),
      );
      const last = messages[messages.length - 1];
      this.channels.push({
        channel: {
          id: channelId,
          type: seed.members.length > 2 ? "group" : "direct",
          name: seed.name,
          frozen: false,
          member_count: seed.members.length,
          settings: null,
          extra_data: null,
          last_message_at: last?.created_at ?? null,
          archived_at: null,
          created_at: isoMinutesAgo(10_000),
          updated_at: null,
        },
        messages,
      });
      this.unread.set(channelId, seed.unread);
      this.memberIds.set(channelId, seed.members);
    }
  }

  channelIds(): string[] {
    return this.channels.map((c) => c.channel.id);
  }

  row(channelId: string): ChannelRow | undefined {
    return this.channels.find((c) => c.channel.id === channelId);
  }

  members(channelId: string): Array<Record<string, unknown>> {
    const ids = this.memberIds.get(channelId) ?? [];
    const unread = this.unread.get(channelId) ?? 0;
    return ids.map((userId) => ({
      channel_id: channelId,
      user_id: userId,
      role: userId === ME ? "owner" : "member",
      unread_count: userId === ME ? unread : 0,
      notifications: true,
      joined_at: isoMinutesAgo(10_000),
      left_at: null,
      muted_until: null,
      last_read_at: null,
      last_read_message_id: null,
    }));
  }

  setUnread(channelId: string, value: number): void {
    this.unread.set(channelId, Math.max(0, value));
  }

  /** Append an incoming message (from a peer) and bump unread + last activity. */
  appendIncoming(channelId: string, senderId: string, body: string): Message {
    const row = this.row(channelId);
    if (!row) {
      throw new Error(`unknown channel ${channelId}`);
    }
    const message = emptyMessage({
      id: id("m"),
      channel_id: channelId,
      sender_id: senderId,
      body,
      created_at: new Date().toISOString(),
    });
    row.messages.push(message);
    row.channel.last_message_at = message.created_at;
    this.setUnread(channelId, (this.unread.get(channelId) ?? 0) + 1);
    return message;
  }

  /** Append my own server-acked message (called by the send handler). */
  appendOwn(channelId: string, body: string, clientMessageId: string | null): Message {
    const row = this.row(channelId);
    if (!row) {
      throw new Error(`unknown channel ${channelId}`);
    }
    const message = emptyMessage({
      id: id("m"),
      channel_id: channelId,
      sender_id: ME,
      body,
      client_message_id: clientMessageId,
      created_at: new Date().toISOString(),
    });
    row.messages.push(message);
    row.channel.last_message_at = message.created_at;
    return message;
  }
}

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

function cursorPage<T>(data: T[]): unknown {
  return {
    data,
    links: { first: null, last: null, prev: null, next: null },
    meta: { path: "", per_page: 50, next_cursor: null, prev_cursor: null },
  };
}

/**
 * Build an injectable fetch over the db. Routes the handful of endpoints the
 * playground exercises; everything else returns an empty 204 so the demo never
 * crashes on an unhandled call.
 */
function makeFetch(db: MockDb): FetchLike {
  return async (rawUrl, init) => {
    const method = (init?.method ?? "GET").toUpperCase();
    const url = new URL(rawUrl);
    // Path after the `api/v1/chatom` prefix.
    const path = url.pathname.replace(/^.*\/api\/v1\/chatom/, "");

    // GET /channels
    if (method === "GET" && path === "/channels") {
      return jsonResponse(cursorPage(db.channels.map((c) => c.channel)));
    }

    // GET /channels/{id}/messages  → newest-first
    const msgList = path.match(/^\/channels\/([^/]+)\/messages$/);
    if (method === "GET" && msgList) {
      const row = db.row(decodeURIComponent(msgList[1]!));
      const data = row ? [...row.messages].reverse() : [];
      return jsonResponse(cursorPage(data));
    }

    // POST /channels/{id}/messages → echo a server message (reconciled by cmid)
    const msgSend = path.match(/^\/channels\/([^/]+)\/messages$/);
    if (method === "POST" && msgSend) {
      const channelId = decodeURIComponent(msgSend[1]!);
      const payload = parseBody(init);
      const body = typeof payload.body === "string" ? payload.body : "";
      const cmid = typeof payload.client_message_id === "string" ? payload.client_message_id : null;
      const message = db.appendOwn(channelId, body, cmid);
      return jsonResponse(message, 201);
    }

    // POST /channels/{id}/read → clear unread
    const read = path.match(/^\/channels\/([^/]+)\/read$/);
    if (method === "POST" && read) {
      const channelId = decodeURIComponent(read[1]!);
      db.setUnread(channelId, 0);
      return jsonResponse({ channel_id: channelId, unread_count: 0 });
    }

    // Typing / presence / everything else → 204 no-op.
    return new Response(null, { status: 204 });
  };
}

function parseBody(init: RequestInit | undefined): Record<string, unknown> {
  if (!init?.body || typeof init.body !== "string") {
    return {};
  }
  try {
    return JSON.parse(init.body) as Record<string, unknown>;
  } catch {
    return {};
  }
}

/** A live demo handle the UI drives (timer + buttons). */
export interface MockChat {
  chat: ChatomChat;
  db: MockDb;
  /** Push a peer message into a channel over the transport (and the db). */
  simulateIncoming(channelId: string): void;
  /** Seed the store roster so unread badges render before a channel is opened. */
  preloadRosters(): void;
}

const SAMPLE_INCOMING = [
  "Just pushed a fix, can you pull?",
  "What do you think about the new spacing?",
  "Heads up — standup moved to 11.",
  "Looks great on my end 🎉",
  "Did the CI go green?",
  "Sharing the build link in a sec.",
];

/** Construct the whole mock: client on the fake fetch + a connected transport. */
export function createMockChat(): MockChat {
  const db = new MockDb();
  const client = new ChatomClient({
    baseUrl: "https://playground.local/api/v1/chatom",
    fetch: makeFetch(db),
  });
  const transport = new FakeTransport();
  const chat = new ChatomChat({ client, transport, userId: ME, generateId: () => id("cmid") });
  chat.connect();

  function simulateIncoming(channelId: string): void {
    const peers = (db.row(channelId)?.channel.member_count ?? 0) > 2
      ? PEERS
      : PEERS.filter((p) => db.members(channelId).some((m) => m.user_id === p.id));
    const peer = (peers[Math.floor(Math.random() * peers.length)] ?? PEERS[0])!;
    const body = SAMPLE_INCOMING[Math.floor(Math.random() * SAMPLE_INCOMING.length)]!;
    const message = db.appendIncoming(channelId, peer.id, body);
    // Drive the same path a real broadcast would: the transport event updates
    // the store live (the channel must be watched for the subscription to exist).
    transport.emit(channelName(channelId), "message.created", message);
  }

  function preloadRosters(): void {
    for (const channelId of db.channelIds()) {
      chat.store.upsertMembers(
        channelId,
        db.members(channelId) as unknown as Parameters<typeof chat.store.upsertMembers>[1],
      );
    }
  }

  return { chat, db, simulateIncoming, preloadRosters };
}
