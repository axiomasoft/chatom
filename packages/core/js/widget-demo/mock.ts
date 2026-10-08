/**
 * In-memory mock backend for the `@axiomasoft/chatom/widget` demo — no network, no socket.
 *
 * Mirrors `apps/playground/src/mock.ts`: an injectable fake `fetch` that
 * serves seed data + routes sends against the real `api/v1/chatom` REST contract,
 * plus a `FakeTransport` for live `message.created` pushes. The widget consumes
 * BOTH through the element's JS API:
 *
 *   el.configure({ baseUrl, actorId, fetch: mockFetch, transport: fakeTransport })
 *
 * so the demo proves the Web Component end-to-end with zero backend.
 */

import {
  FakeTransport,
  channelName,
  type Channel,
  type ChannelMember,
  type FetchLike,
  type Message,
  type RecoverySnapshot,
} from "@axiomasoft/chatom";

/** The acting user — their sends render on the right. */
export const ME = "u-me";

interface Peer {
  id: string;
  name: string;
}

const PEERS: Peer[] = [
  { id: "u-anna", name: "Anna Schmidt" },
  { id: "u-ben", name: "Ben Carter" },
  { id: "u-chloe", name: "Chloé Martin" },
];

const DISPLAY_NAMES: Record<string, string> = {
  [ME]: "You",
  ...Object.fromEntries(PEERS.map((p) => [p.id, p.name])),
};

const AVATARS: Record<string, string> = {
  "u-anna": "https://i.pravatar.cc/96?img=47",
  "u-ben": "https://i.pravatar.cc/96?img=12",
  // chloe intentionally has NO avatar → exercises the initials fallback.
};

export function nameFor(userId: string): string {
  return DISPLAY_NAMES[userId] ?? userId;
}
export function avatarFor(userId: string): string | null {
  return AVATARS[userId] ?? null;
}

let seq = 0;
function id(prefix: string): string {
  seq += 1;
  return `${prefix}-${Date.now().toString(36)}-${seq.toString(36)}`;
}

function isoMinutesAgo(minutes: number): string {
  return new Date(Date.now() - minutes * 60_000).toISOString();
}

function emptyMessage(
  over: Partial<Message> & Pick<Message, "id" | "channel_id" | "sender">,
): Message {
  const message: Message = {
    content: null,
    nodes: [],
    position: 0,
    revision: 1,
    viewer_state: null,
    type: "regular",
    status: "sent",
    body: "",
    silent: false,
    reply_to_id: null,
    parent_id: null,
    reaction_summary: null,
    client_message_id: null,
    extra_data: null,
    edited_at: null,
    created_at: isoMinutesAgo(0),
    updated_at: "2026-01-01T00:00:00Z",
    extra: null,
    ...over,
  };
  // The server always derives the canonical document from the body; realtime carries it.
  const text = message.body;
  return message.content === null && text !== null && text !== ""
    ? { ...message, content: { schemaVersion: 1, type: "doc", content: [{ type: "paragraph", content: [{ type: "text", text }] }] } }
    : message;
}

interface SeedLine {
  from: string;
  body: string;
  minutesAgo: number;
  reactions?: Record<string, number>;
}

interface ChannelSeed {
  name: string;
  members: string[];
  unread: number;
  lines: SeedLine[];
}

const SEEDS: ChannelSeed[] = [
  {
    name: "Support",
    members: [ME, "u-anna"],
    unread: 1,
    lines: [
      {
        from: "u-anna",
        body: "Hi! 👋 Thanks for reaching out — how can we help?",
        minutesAgo: 12,
      },
      {
        from: ME,
        body: "I'm embedding the chat widget on my site.",
        minutesAgo: 9,
      },
      {
        from: "u-anna",
        body: "Perfect — just drop the <chatom-widget> tag and you're done 🎉",
        minutesAgo: 7,
        reactions: { "👍": 1 },
      },
    ],
  },
  {
    name: "Sales",
    members: [ME, "u-ben"],
    unread: 0,
    lines: [
      {
        from: "u-ben",
        body: "Happy to walk you through pricing whenever you're ready.",
        minutesAgo: 180,
      },
      { from: ME, body: "Will do, thanks Ben.", minutesAgo: 175 },
    ],
  },
  {
    name: "Product feedback",
    members: [ME, "u-anna", "u-ben", "u-chloe"],
    unread: 3,
    lines: [
      {
        from: "u-chloe",
        body: "Shadow DOM isolation is working great on our landing page.",
        minutesAgo: 60,
      },
      {
        from: "u-ben",
        body: "No CSS leaks at all, even with our aggressive resets.",
        minutesAgo: 40,
        reactions: { "🔥": 2 },
      },
      { from: "u-anna", body: "Ship it.", minutesAgo: 5 },
    ],
  },
];

interface ChannelRow {
  channel: Channel;
  messages: Message[];
}

class MockDb {
  readonly channels: ChannelRow[] = [];
  private readonly unread = new Map<string, number>();
  private readonly memberIds = new Map<string, string[]>();

  constructor() {
    for (const seed of SEEDS) {
      const channelId = id("ch");
      const messages = seed.lines.map((line, index) =>
        emptyMessage({
          id: id("m"),
          channel_id: channelId,
          sender: { type: "user", id: line.from },
          body: line.body,
          position: index + 1,
          created_at: isoMinutesAgo(line.minutesAgo),
          ...(line.reactions ? { reaction_summary: line.reactions } : {}),
        }),
      );
      const last = messages[messages.length - 1];
      this.channels.push({
        channel: {
          locked_at: null,
          title: null,

          id: channelId,
          type: seed.members.length > 2 ? "group" : "direct",
          name: seed.name,
          frozen: false,
          revision: 1,
          member_count: seed.members.length,
          settings: null,
          extra_data: null,
          last_message_at: last?.created_at ?? null,
          archived_at: null,
          created_at: isoMinutesAgo(10_000),
          updated_at: "2026-01-01T00:00:00Z",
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

  unreadCount(channelId: string): number {
    return this.unread.get(channelId) ?? 0;
  }

  members(channelId: string): ChannelMember[] {
    const ids = this.memberIds.get(channelId) ?? [];
    return ids.map((userId) => ({
      channel_id: channelId,
      member: { type: "user", id: userId },
      role: userId === ME ? "owner" : "member",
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

  appendIncoming(channelId: string, senderId: string, body: string): Message {
    const row = this.row(channelId);
    if (!row) throw new Error(`unknown channel ${channelId}`);
    const message = emptyMessage({
      id: id("m"),
      channel_id: channelId,
      sender: { type: "user", id: senderId },
      body,
      position: row.messages.length + 1,
      created_at: new Date().toISOString(),
    });
    row.messages.push(message);
    row.channel.last_message_at = message.created_at;
    this.setUnread(channelId, (this.unread.get(channelId) ?? 0) + 1);
    return message;
  }

  appendOwn(
    channelId: string,
    body: string,
    clientMessageId: string | null,
  ): Message {
    const row = this.row(channelId);
    if (!row) throw new Error(`unknown channel ${channelId}`);
    const message = emptyMessage({
      id: id("m"),
      channel_id: channelId,
      sender: { type: "user", id: ME },
      body,
      position: row.messages.length + 1,
      client_message_id: clientMessageId,
      created_at: new Date().toISOString(),
    });
    row.messages.push(message);
    row.channel.last_message_at = message.created_at;
    return message;
  }

  findMessage(messageId: string): Message | undefined {
    for (const row of this.channels) {
      const found = row.messages.find((m) => m.id === messageId);
      if (found) return found;
    }
    return undefined;
  }
}

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

function cursorPage(data: unknown[]): unknown {
  return {
    data,
    links: { first: null, last: null, prev: null, next: null },
    meta: { path: "", per_page: 50, next_cursor: null, prev_cursor: null },
  };
}

function parseBody(init: RequestInit | undefined): Record<string, unknown> {
  if (!init?.body || typeof init.body !== "string") return {};
  try {
    return JSON.parse(init.body) as Record<string, unknown>;
  } catch {
    return {};
  }
}

type Emit = (channelId: string, event: string, payload: unknown) => void;

function makeFetch(db: MockDb, emit: Emit): FetchLike {
  return  (rawUrl, init) => {

    const method = (init?.method ?? "GET").toUpperCase();
    const url = new URL(rawUrl);
    const path = url.pathname.replace(/^.*\/api\/v1\/chatom/, "");

    if (method === "GET" && path === "/channels") {
      return Promise.resolve(jsonResponse(cursorPage(db.channels.map((c) => c.channel))));
    }

    const recovery = /^\/channels\/([^/]+)\/recovery$/.exec(path);
    if (method === "GET" && recovery) {
      const channelId = decodeURIComponent(required(recovery[1]));
      const row = db.row(channelId);
      if (!row) return Promise.resolve(jsonResponse({ message: "Unknown channel" }, 404));
      const snapshot: RecoverySnapshot = {
        schema: 1, core_only: true, disposition: "replace", reason: null,
        checkpoint: `demo:${channelId}:${String(row.messages.length)}`, checkpoint_verdict: "issued",
        high_position: row.messages.length, channel: { ...row.channel },
        members: db.members(channelId).map((member) => ({ ...member, revision: 1 })),
        removed_members: [],
        messages: row.messages.map((message) => ({ ...message, visible: true, deleted: false })),
        reactions: row.messages.flatMap((message) =>
          Object.entries(message.reaction_summary ?? {}).flatMap(([emoji, count]) =>
            Array.from({ length: count }, (_, index) => ({
              id: `${message.id}:${emoji}:${String(index)}`, message_id: message.id, emoji,
              reactor: db.members(channelId)[index % row.channel.member_count]?.member ?? { type: "user", id: ME },
            })),
          ),
        ),
        pins: [], nodes: [], viewer: { last_read_position: null },
        history_cursor: null, history_continuation: null,
        replacement: ["channel", "members", "messages", "reactions", "pins", "nodes", "viewer"],
      };
      return Promise.resolve(jsonResponse(snapshot));
    }

    const msgList = /^\/channels\/([^/]+)\/messages$/.exec(path);
    if (method === "GET" && msgList) {
      const row = db.row(decodeURIComponent(required(msgList[1])));
      const data = row ? [...row.messages].reverse() : [];
      return Promise.resolve(jsonResponse(cursorPage(data)));
    }
    if (method === "POST" && msgList) {
      const channelId = decodeURIComponent(required(msgList[1]));
      const payload = parseBody(init);
      const body = typeof payload.body === "string" ? payload.body : "";
      const cmid =
        typeof payload.client_message_id === "string"
          ? payload.client_message_id
          : null;
      const message = db.appendOwn(channelId, body, cmid);
      return Promise.resolve(jsonResponse({ data: message }, 201));
    }

    const editMatch = /^\/messages\/([^/]+)$/.exec(path);
    if (method === "DELETE" && editMatch) {
      return Promise.resolve(new Response(null, { status: 204 }));
    }

    const react = /^\/messages\/([^/]+)\/reactions$/.exec(path);
    if (react) {
      const messageId = decodeURIComponent(required(react[1]));
      const payload = parseBody(init);
      const emoji = typeof payload.emoji === "string" ? payload.emoji : "👍";
      const message = db.findMessage(messageId);
      if (message) {
        emit(
          message.channel_id,
          method === "POST" ? "reaction.added" : "reaction.removed",
          {
            message_id: message.id,
            channel_id: message.channel_id,
            reactor: { type: "user", id: ME },
            emoji,
          },
        );
      }
      return Promise.resolve(method === "POST"
        ? jsonResponse(
            { data: {
              id: id("r"),
              message_id: messageId,
              reactor: { type: "user", id: ME },
              emoji,
              created_at: "2026-01-01T00:00:00Z",
            } },
            201,
          )
        : new Response(null, { status: 204 }));
    }

    const read = /^\/channels\/([^/]+)\/read$/.exec(path);
    if (method === "POST" && read) {
      const channelId = decodeURIComponent(required(read[1]));
      db.setUnread(channelId, 0);
      return Promise.resolve(jsonResponse({ channel_id: channelId, unread_count: 0 }));
    }

    // typing / presence / unhandled → no-op.
    return Promise.resolve(new Response(null, { status: 204 }));
  };
}

const SAMPLE_INCOMING = [
  "Just checking in — everything working on your end?",
  "Let me know if you have any questions! cc @me",
  "Heads up — we just shipped a new release 🚀",
  "Thanks for the feedback, really appreciate it 🙏",
];

/** Everything the demo needs to wire a widget against the mock. */
export interface WidgetMock {
  fetch: FetchLike;
  transport: FakeTransport;
  db: MockDb;
  /** The attachment-free seed roster, for preloading unread badges. */
  rosters(): {
    channelId: string;
    members: ChannelMember[];
    unreadCount: number;
  }[];
  /** Push a peer message into a channel over the transport (and the db). */
  simulateIncoming(channelId?: string): void;
}

export function createWidgetMock(): WidgetMock {
  const db = new MockDb();
  const transport = new FakeTransport();
  const emit: Emit = (channelId, event, payload) => {
    const data = payload as Record<string, unknown>;
    const actor = (data.sender ?? data.reactor) as { type: string; id: string };
    transport.emit(channelName(channelId), event, {
      specversion: "1.0", id: id("event"), source: "chatom://widget-demo/spaces/default",
      type: `chatom.${event}`, time: new Date().toISOString(),
      datacontenttype: "application/json", dataschema: `urn:chatom:event:chatom.${event}:1`,
      subject: `channels/${channelId}`, chatomspace: "default",
      chatomactor: `${actor.type}:${actor.id}`, chatomorigin: "human",
      ...(event === "message.created" ? { chatomposition: data.position, chatomrevision: data.revision } : {}),
      data: payload,
    });
  };
  const fetch = makeFetch(db, emit);

  function simulateIncoming(channelId?: string): void {
    const target = channelId ?? db.channelIds()[0];
    if (!target) return;
    const peer = required(PEERS[Math.floor(Math.random() * PEERS.length)]);
    const body =
      required(SAMPLE_INCOMING[Math.floor(Math.random() * SAMPLE_INCOMING.length)]);
    const message = db.appendIncoming(target, peer.id, body);
    emit(target, "message.created", message);
  }

  function rosters(): {
    channelId: string;
    members: ChannelMember[];
    unreadCount: number;
  }[] {
    return db
      .channelIds()
      .map((channelId) => ({ channelId, members: db.members(channelId), unreadCount: db.unreadCount(channelId) }));
  }

  return { fetch, transport, db, rosters, simulateIncoming };
}

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
