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
  type Attachment,
  type Channel,
  type MessageDocument,
  type FetchLike,
  type Message,
  type MessageExtension,
  type Member,
} from "@axiomasoft/chatom";
import { mockEvent, mockRecovery, type MockEmit } from "./mockWire.js";
import type { MentionResolver } from "@axiomasoft/chatom/vue";

/** The acting user. Their messages render on the right. */
export const ME = "u-me";

interface Peer {
  id: string;
  name: string;
  handle: string;
}

const PEERS: Peer[] = [
  { id: "u-anna", name: "Anna Schmidt", handle: "anna" },
  { id: "u-ben", name: "Ben Carter", handle: "ben" },
  { id: "u-chloe", name: "Chloé Martin", handle: "chloe" },
  { id: "u-dmitry", name: "Dmitry V.", handle: "dmitry" },
];

export const DISPLAY_NAMES: Record<string, string> = {
  [ME]: "You",
  ...Object.fromEntries(PEERS.map((p) => [p.id, p.name])),
};

/** Deterministic avatar urls keyed by id (DiceBear-style placeholders). */
export const AVATARS: Record<string, string> = {
  "u-anna": "https://i.pravatar.cc/96?img=47",
  "u-ben": "https://i.pravatar.cc/96?img=12",
  // chloe + dmitry intentionally have NO avatar → exercise the initials fallback.
};

/** `@handle` → actor resolver for mention chips in the playground. */
export const MENTIONS: MentionResolver = {
  idFor: (handle) => PEERS.find((p) => p.handle === handle)?.id,
  nameFor: (handle) => PEERS.find((p) => p.handle === handle)?.name ?? handle,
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

function emptyMessage(
  over: Partial<Message> & Pick<Message, "id" | "channel_id" | "sender">,
): Message {
  return {
    type: "regular",
    status: "sent",
    sender_kind: "human",
    body: "",
    content: null,
    nodes: [],
    viewer_state: null,
    position: 0,
    revision: 1,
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
}

interface SeedLine {
  from: string;
  body: string;
  minutesAgo: number;
  reactions?: Record<string, number>;
  attachments?: Attachment[];
  /** Optional canonical JSON document — renders through ChatomContent (Slice 2). */
  content?: MessageDocument;
  /** Optional resolved nodes[] companion (Slice 4/5) — keyed by instanceId. */
  nodes?: MessageExtension[];
}

/**
 * A demo image for the `chatom.image` extension node (Slice 5). The same value is
 * also placed on the message's `attachments[]` so the node's `attachmentIndex`
 * resolves it — proving the render-only image reuses `attachments[]` (zero new
 * storage). The poll fallback message keeps no attachments, so this lives at
 * index 0 of the rich-demo message's attachments.
 */
const RICH_DEMO_IMAGE: Attachment = demoImage("token-ramp", 265);

/**
 * The single-select poll config (Slice 7c). Matches the `@axiomasoft/chatom-poll/vue` contract:
 * `{ question, options: [{ id, label }], allowMultiselect }`.
 */
export const POLL_SINGLE_CONFIG = {
  question: "Lunch on Friday?",
  options: [
    { id: "pizza", label: "Pizza" },
    { id: "sushi", label: "Sushi" },
    { id: "salad", label: "Salad" },
  ],
  allowMultiselect: false,
} as const;

/** The multiselect poll config (Slice 7c). */
export const POLL_MULTI_CONFIG = {
  question: "Which days work for the workshop?",
  options: [
    { id: "mon", label: "Monday" },
    { id: "wed", label: "Wednesday" },
    { id: "fri", label: "Friday" },
  ],
  allowMultiselect: true,
} as const;

/**
 * A sample rich document (Slice 2 + Slice 5 demo): a paragraph with bold/italic
 * text, a mention, a link and an emoji; then an UNKNOWN node type (forward-compat
 * fallback); a `chatom.link-card` extension node (renders richly via the default
 * renderer); a `chatom.image` extension node (renders from `attachments[0]`); and
 * an UNREGISTERED extension slug (`chatom.poll`) that still falls through to its
 * `fallbackText`. `body` is the derived plaintext fallback.
 */
const RICH_DEMO_DOC: MessageDocument = {
  schemaVersion: 1,
  type: "doc",
  content: [
    {
      type: "paragraph",
      content: [
        { type: "text", text: "This message is a " },
        { type: "text", text: "JSON document", marks: [{ type: "bold" }] },
        { type: "text", text: " — " },
        { type: "text", text: "bold", marks: [{ type: "bold" }] },
        { type: "text", text: ", " },
        { type: "text", text: "italic", marks: [{ type: "italic" }] },
        { type: "text", text: " and " },
        { type: "text", text: "code", marks: [{ type: "code" }] },
        { type: "text", text: " all walk one registry. " },
        { type: "emoji", attrs: { emoji: "🎉" } },
      ],
    },
    {
      type: "paragraph",
      content: [
        {
          type: "mention",
          attrs: { userId: "u-anna", label: "@Anna Schmidt" },
        },
        { type: "text", text: " see the " },
        {
          type: "link",
          attrs: { href: "https://github.com/chatom" },
          content: [{ type: "text", text: "renderer docs" }],
        },
        { type: "text", text: " — both nest inside paragraphs." },
      ],
    },
    // An unknown node type (a newer/older server). It must render its
    // fallbackText via unknownNode, never blank the message.
    {
      type: "callout",
      attrs: {
        fallbackText: "ℹ️ Unknown node type → rendered via the fallback.",
      },
    } as never,
    // A render-only link-card extension (Slice 5) — renders richly via the
    // default LinkCardRenderer (no consumer registration needed). The node
    // snapshot carries the whole payload; the resolved nodes[] entry below
    // overrides it (here with the same data).
    {
      type: "extension",
      attrs: {
        status: "ok",
        reason: null,

        ext: "chatom.link-card",
        instanceId: "demo-card-1",
        version: 1,
        data: {
          url: "https://chatom.dev/docs/nodes",
          title: "chatom nodes — one registry, many engines",
          description:
            "Custom nodes inside the message document render through a per-slug renderer registry, falling back to fallbackText.",
          imageUrl: "https://i.pravatar.cc/300?img=5",
        },
        fallbackText: "🔗 chatom nodes — one registry, many engines",
      },
    },
    // A render-only image extension (Slice 5) — references attachments[0] via
    // attachmentIndex, reusing the existing attachment binary (zero new storage).
    {
      type: "extension",
      attrs: {
        status: "ok",
        reason: null,

        ext: "chatom.image",
        instanceId: "demo-image-1",
        version: 1,
        data: { attachmentIndex: 0, alt: "Token ramp preview" },
        fallbackText: "🖼 Token ramp preview",
      },
    },
    {
      type: "paragraph",
      content: [
        // A `chatom.poll` extension node (Slice 7c). The playground registers the
        // @axiomasoft/chatom-poll/vue PollRenderer, so this renders as a real poll inline in the
        // chat history (no resolved aggregate entry → it starts at 0 votes; the
        // dedicated PollDemo below drives the interactive vote round-trip). An engine
        // WITHOUT the renderer would still fall through to fallbackText.
        {
          type: "extension",
          attrs: {
            status: "ok",
            reason: null,

            ext: "chatom.poll",
            instanceId: "demo-poll-inline-1",
            version: 1,
            data: { ...POLL_SINGLE_CONFIG },
            fallbackText: "📊 Poll: Lunch on Friday? (Pizza / Sushi / Salad)",
          },
        },
      ],
    },
    // A STATEFUL interactive extension (Slice 6b demo): the playground registers a
    // `test.counter` renderer (NOT shipped in @axiomasoft/chatom/vue) that dispatches an
    // "increment" action via useExtensionAction — optimistic flip → POST →
    // reconcile, with the actor's own extension.updated echo deduped.
    {
      type: "extension",
      attrs: {
        status: "ok",
        reason: null,

        ext: "test.counter",
        instanceId: "demo-counter-1",
        version: 1,
        data: { count: 0, label: "Increment me" },
        fallbackText: "🔢 Counter: 0",
      },
    },
  ],
};

/**
 * The resolved `nodes[]` companion for the rich-demo message (Slice 4 shape).
 * Each entry is keyed by the document node's `instanceId`; the resolved `data`
 * OVERRIDES the node snapshot. Render-only kinds simply pass their snapshot
 * through (here the same payload), proving the merge path end-to-end. The
 * unregistered `chatom.poll` node has no resolved entry — it falls back to
 * fallbackText regardless.
 */
const RICH_DEMO_EXTENSIONS: MessageExtension[] = [
  {
    status: "ok",
    reason: null,

    type: "chatom.link-card",
    version: 1,
    instanceId: "demo-card-1",
    fallbackText: "🔗 chatom nodes — one registry, many engines",
    data: {
      url: "https://chatom.dev/docs/nodes",
      title: "chatom nodes — one registry, many engines",
      description:
        "Custom nodes inside the message document render through a per-slug renderer registry, falling back to fallbackText.",
      imageUrl: "https://i.pravatar.cc/300?img=5",
    },
  },
  {
    status: "ok",
    reason: null,

    type: "chatom.image",
    version: 1,
    instanceId: "demo-image-1",
    fallbackText: "🖼 Token ramp preview",
    data: { attachmentIndex: 0, alt: "Token ramp preview" },
  },
  // The stateful counter's resolved companion (Slice 6b) — its aggregate `count`
  // is mutated server-side by the action endpoint and echoed via extension.updated.
  {
    status: "ok",
    reason: null,

    type: "test.counter",
    version: 1,
    instanceId: "demo-counter-1",
    fallbackText: "🔢 Counter: 0",
    data: { count: 0, label: "Increment me" },
  },
  // Two `chatom.poll` resolved companions (Slice 7c) — rendered by @axiomasoft/chatom-poll/vue's
  // PollRenderer. The aggregate `data` carries BOTH the poll config (question/
  // options/allowMultiselect — the mock's votePoll reads `options` from here) and
  // the live aggregate (tallies/totalVotes), seeded with a couple of votes so the
  // bars start non-empty. `vote` actions recompute tallies and echo via
  // extension.updated; the action response also carries the actor's own `voted`.
  {
    status: "ok",
    reason: null,

    type: "chatom.poll",
    version: 1,
    instanceId: "demo-poll-single-1",
    fallbackText: "📊 Lunch on Friday? (Pizza / Sushi / Salad)",
    data: {
      ...POLL_SINGLE_CONFIG,
      tallies: { pizza: 3, sushi: 2, salad: 1 },
      totalVotes: 6,
    },
  },
  {
    status: "ok",
    reason: null,

    type: "chatom.poll",
    version: 1,
    instanceId: "demo-poll-multi-1",
    fallbackText: "📊 Which days work? (Mon / Wed / Fri)",
    data: {
      ...POLL_MULTI_CONFIG,
      tallies: { mon: 2, wed: 4, fri: 3 },
      totalVotes: 9,
    },
  },
];

interface ChannelSeed {
  name: string;
  members: string[];
  unread: number;
  lines: SeedLine[];
}

/**
 * A demo image attachment. Uses an https placeholder url (picsum) keyed by the
 * label so it always renders through the attachment/img `SAFE_PROTOCOL` guard —
 * a `data:` url would (correctly) be treated as unsafe and render inert.
 */
function demoImage(label: string, hue: number): Attachment {
  const seed = encodeURIComponent(label);
  return {
    type: "image",
    url: `https://picsum.photos/seed/${seed}/240/160`,
    size_bytes: 12_000 + hue,
    name: `${label}.jpg`,
    meta: { width: 240, height: 160 },
  };
}

/** A demo file attachment (chip — the url is illustrative). */
function demoFile(name: string, bytes: number): Attachment {
  return {
    type: "document",
    url: `https://files.local/${name}`,
    size_bytes: bytes,
    name,
    meta: null,
  };
}

/**
 * A realistic 64-bar waveform (int 0..100) for the seeded voice message (Slice 2c).
 * Varied heights so the `@axiomasoft/chatom-voice-message/vue` player draws a lively bar chart; not
 * derived from the actual clip (a demo fixture), which is fine for a render-only
 * player. `waveform_version: 1` matches the current peak encoding.
 */
const VOICE_WAVEFORM_PEAKS: number[] = [
  8, 14, 22, 35, 48, 60, 71, 66, 54, 43, 30, 24, 33, 47, 62, 78, 88, 92, 81, 69,
  55, 40, 28, 19, 12, 20, 34, 50, 67, 82, 95, 100, 90, 74, 58, 45, 36, 27, 18,
  25, 38, 52, 64, 77, 85, 79, 63, 49, 37, 29, 41, 56, 70, 84, 73, 59, 46, 32,
  21, 15, 26, 39, 51, 34,
];

/**
 * The voice attachment backing the seeded `chatom.voice-message` node (Slice 2c). `url`
 * points at a small OGG clip bundled in `public/` so the play button actually
 * plays offline with no network dependency. `meta` carries the duration and the
 * waveform peaks the player renders; `attachmentIndex: 0` in the node resolves it.
 */
const VOICE_NOTE_ATTACHMENT: Attachment = {
  type: "voice",
  url: "/voice-note.ogg",
  size_bytes: 6_205,
  name: "note.ogg",
  meta: {
    duration_ms: 18_342,
    waveform_peaks: VOICE_WAVEFORM_PEAKS,
    waveform_version: 1,
  },
};

/**
 * A message document carrying a single `chatom.voice-message` extension node (Slice 2c).
 * The node references `attachments[0]` (the voice clip) via `attachmentIndex`; the
 * `@axiomasoft/chatom-voice-message/vue` `VoiceMessageRenderer` resolves it and plays it locally. An engine
 * WITHOUT the renderer falls through to `fallbackText`.
 */
const VOICE_DEMO_DOC: MessageDocument = {
  schemaVersion: 1,
  type: "doc",
  content: [
    {
      type: "extension",
      attrs: {
        status: "ok",
        reason: null,

        ext: "chatom.voice-message",
        instanceId: "voice-1",
        version: 1,
        fallbackText: "[voice message]",
        data: { attachmentIndex: 0 },
      },
    } as never,
  ],
};

/** Extract the option ids from a `chatom.poll` instance's config data. */
function pollOptionIds(data: Record<string, unknown>): string[] {
  const options = data.options;
  if (!Array.isArray(options)) {
    return [];
  }
  const ids: string[] = [];
  for (const option of options) {
    const id = (option as { id?: unknown }).id;
    if (typeof id === "string" && id.length > 0) {
      ids.push(id);
    }
  }
  return ids;
}

const SEEDS: ChannelSeed[] = [
  {
    name: "Design crew",
    members: [ME, "u-anna", "u-ben", "u-chloe"],
    unread: 2,
    lines: [
      {
        from: "u-anna",
        body: "Morning @me! Pushed the new token palette to the branch.",
        minutesAgo: 240,
      },
      {
        from: "u-ben",
        body: "Nice — the dark theme finally looks right 🌙",
        minutesAgo: 232,
        reactions: { "👍": 2, "🔥": 1 },
      },
      {
        from: "u-anna",
        body: "Here's the bubble comparison, before/after:",
        minutesAgo: 230,
        attachments: [demoImage("before", 12), demoImage("after", 265)],
      },
      {
        from: ME,
        body: "Agreed @anna, the slate ramp reads much cleaner now.",
        minutesAgo: 228,
      },
      {
        from: ME,
        body: "I'll wire the runtime toggle into the header.",
        minutesAgo: 227,
      },
      {
        from: "u-chloe",
        body: "Can we bump the bubble radius a touch? Feels boxy on mobile. cc @ben",
        minutesAgo: 200,
      },
      {
        from: "u-anna",
        body: "Sure, 16px → already in the lg token.",
        minutesAgo: 30,
      },
      {
        from: "u-anna",
        // Slice 2 + Slice 5 demo: the canonical JSON document renderer with
        // render-only extension nodes (link-card + image) and an unregistered
        // slug that still falls back. attachments[0] backs the chatom.image node.
        body:
          "This message is a JSON document — bold, italic and code all walk one " +
          "registry. 🎉 @Anna Schmidt see the renderer docs — both nest inside " +
          "paragraphs. ℹ️ Unknown node type → rendered via the fallback. " +
          "🔗 chatom nodes — one registry, many engines 🖼 Token ramp preview " +
          "📊 Poll: Lunch on Friday? (Pizza / Sushi)",
        minutesAgo: 14,
        content: RICH_DEMO_DOC,
        nodes: RICH_DEMO_EXTENSIONS,
        attachments: [RICH_DEMO_IMAGE],
      },
      {
        // Slice 2c: a voice message. Its document carries a single `chatom.voice-message`
        // extension node referencing attachments[0] (the bundled OGG clip); the
        // playground registers @axiomasoft/chatom-voice-message/vue's VoiceMessageRenderer, so this renders as a
        // real inline player (waveform + duration + seek + speed). An engine
        // without the renderer falls through to the `[voice message]` fallbackText.
        from: "u-chloe",
        body: "[voice message]",
        minutesAgo: 8,
        content: VOICE_DEMO_DOC,
        attachments: [VOICE_NOTE_ATTACHMENT],
      },
      {
        from: "u-ben",
        body: "Shipping a preview build now, take a look 👀",
        minutesAgo: 6,
        attachments: [demoFile("preview-build-v0.4.zip", 4_718_592)],
      },
    ],
  },
  {
    name: "Ben Carter",
    members: [ME, "u-ben"],
    unread: 0,
    lines: [
      {
        from: "u-ben",
        body: "Are you around for a quick sync at 3?",
        minutesAgo: 1440,
      },
      { from: ME, body: "Yep, ping me here.", minutesAgo: 1438 },
      { from: "u-ben", body: "👍", minutesAgo: 1437 },
      {
        from: "u-ben",
        body: "Actually — moved it to 3:30, hope that's ok.",
        minutesAgo: 90,
      },
      { from: ME, body: "Works for me.", minutesAgo: 85 },
    ],
  },
  {
    name: "Release ops",
    members: [ME, "u-anna", "u-dmitry"],
    unread: 5,
    lines: [
      {
        from: "u-dmitry",
        body: "v0.4 RC is tagged. Running the smoke suite.",
        minutesAgo: 60,
      },
      {
        from: "u-dmitry",
        body: "Playground build is green ✅",
        minutesAgo: 58,
        reactions: { "🎉": 3 },
      },
      {
        from: "u-anna",
        body: "Token CSS is emitting both style.css and theme.css now.",
        minutesAgo: 40,
      },
      {
        from: "u-dmitry",
        body: "Confirmed. Cascade layers in the right order.",
        minutesAgo: 12,
      },
      {
        from: "u-dmitry",
        body: "Anyone want to take the changelog?",
        minutesAgo: 4,
      },
    ],
  },
  {
    name: "Watercooler",
    members: [ME, "u-anna", "u-ben", "u-chloe", "u-dmitry"],
    unread: 0,
    lines: [
      {
        from: "u-chloe",
        body: "Coffee machine is fixed, crisis averted ☕",
        minutesAgo: 300,
      },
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
          sender: { type: "user", id: line.from },
          body: line.body,
          created_at: isoMinutesAgo(line.minutesAgo),
          ...(line.reactions ? { reaction_summary: line.reactions } : {}),
          ...(line.attachments ? { attachments: line.attachments } : {}),
          ...(line.content ? { content: line.content } : {}),
          ...(line.nodes ? { nodes: line.nodes } : {}),
        }),
      );
      const last = messages[messages.length - 1];
      this.channels.push({
        channel: {
          locked_at: null,
          title: null,

          id: channelId,
          revision: 1,
          type: seed.members.length > 2 ? "group" : "direct",
          name: seed.name,
          frozen: false,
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

  members(channelId: string): Member[] {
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

  /** Append an incoming message (from a peer) and bump unread + last activity. */
  appendIncoming(channelId: string, senderId: string, body: string): Message {
    const row = this.row(channelId);
    if (!row) {
      throw new Error(`unknown channel ${channelId}`);
    }
    const message = emptyMessage({
      id: id("m"),
      channel_id: channelId,
      sender: { type: "user", id: senderId },
      body,
      created_at: new Date().toISOString(),
    });
    row.messages.push(message);
    row.channel.last_message_at = message.created_at;
    this.setUnread(channelId, (this.unread.get(channelId) ?? 0) + 1);
    return message;
  }

  /** Append my own server-acked message (called by the send handler). */
  appendOwn(
    channelId: string,
    body: string,
    clientMessageId: string | null,
    attachments: Attachment[] = [],
  ): Message {
    const row = this.row(channelId);
    if (!row) {
      throw new Error(`unknown channel ${channelId}`);
    }
    const message = emptyMessage({
      id: id("m"),
      channel_id: channelId,
      sender: { type: "user", id: ME },
      body,
      client_message_id: clientMessageId,
      created_at: new Date().toISOString(),
      ...(attachments.length > 0 ? { attachments } : {}),
    });
    row.messages.push(message);
    row.channel.last_message_at = message.created_at;
    return message;
  }

  /** Find a message by id across channels. */
  findMessage(messageId: string): Message | undefined {
    for (const row of this.channels) {
      const found = row.messages.find((m) => m.id === messageId);
      if (found) {
        return found;
      }
    }
    return undefined;
  }

  /**
   * Bump a `test.counter` extension instance's aggregate state (the demo's
   * server-authoritative mutation). Returns the new `{ data, version, channelId }`
   * — the projected state the action endpoint echoes — or `undefined` if the
   * message/instance is unknown.
   */
  bumpCounter(
    messageId: string,
    instanceId: string,
  ):
    | { data: Record<string, unknown>; version: number; channelId: string }
    | undefined {
    const message = this.findMessage(messageId);
    if (!message || !Array.isArray(message.nodes)) {
      return undefined;
    }
    const entry = message.nodes.find((e) => e.instanceId === instanceId);
    if (!entry) {
      return undefined;
    }
    const current = typeof entry.data.count === "number" ? entry.data.count : 0;
    entry.data = { ...entry.data, count: current + 1 };
    entry.version += 1;
    return {
      data: entry.data,
      version: entry.version,
      channelId: message.channel_id,
    };
  }

  /**
   * Per-poll, per-actor vote record (`instanceId` → `actorId` → selected option
   * ids). The mock's server-authoritative source for recomputing tallies and the
   * actor's own `voted` projection (the real backend's per-viewer projection is a
   * documented limitation — here the mock CAN return it because it holds the votes).
   */
  private readonly pollVotes = new Map<string, Map<string, string[]>>();

  /**
   * Cast a vote on a `chatom.poll` instance (the demo's server-authoritative
   * mutation). `selection` is the actor's FULL new choice (single id wrapped, or
   * the multiselect set). Records it, recomputes the aggregate `tallies`/`totalVotes`
   * across all actors, and returns `{ tallies, totalVotes, voted, version, channelId }`
   * — `voted` is THIS actor's own projected vote (for the REST response). The
   * `extension.updated` broadcast carries only `{ tallies, totalVotes }`.
   */
  votePoll(
    messageId: string,
    instanceId: string,
    actorId: string,
    selection: string[],
  ):
    | {
        tallies: Record<string, number>;
        totalVotes: number;
        voted: string[];
        version: number;
        channelId: string;
      }
    | undefined {
    const message = this.findMessage(messageId);
    if (!message || !Array.isArray(message.nodes)) {
      return undefined;
    }
    const entry = message.nodes.find((e) => e.instanceId === instanceId);
    if (!entry) {
      return undefined;
    }

    // Record this actor's selection (replaces any prior vote — single OR multi).
    let perActor = this.pollVotes.get(instanceId);
    if (!perActor) {
      perActor = new Map<string, string[]>();
      this.pollVotes.set(instanceId, perActor);
    }
    perActor.set(actorId, [...selection]);

    // Recompute the aggregate across every actor. Only known option ids count.
    const optionIds = pollOptionIds(entry.data);
    const tallies: Record<string, number> = {};
    for (const optionId of optionIds) {
      tallies[optionId] = 0;
    }
    let totalVotes = 0;
    for (const choices of perActor.values()) {
      for (const optionId of choices) {
        if (optionId in tallies) {
          tallies[optionId] = (tallies[optionId] ?? 0) + 1;
          totalVotes += 1;
        }
      }
    }

    entry.data = { ...entry.data, tallies, totalVotes };
    entry.version += 1;
    return {
      tallies,
      totalVotes,
      voted: perActor.get(actorId) ?? [],
      version: entry.version,
      channelId: message.channel_id,
    };
  }

  /**
   * Cast a FOREIGN actor's vote for a single option (the "other voter" demo). Picks
   * a stable synthetic actor per option so repeated clicks toggle that actor's vote
   * naturally. Returns the recomputed aggregate for the broadcast, or `undefined`.
   */
  voteForeign(
    messageId: string,
    instanceId: string,
    optionId: string,
  ):
    | {
        tallies: Record<string, number>;
        totalVotes: number;
        version: number;
        channelId: string;
      }
    | undefined {
    const result = this.votePoll(
      messageId,
      instanceId,
      `u-foreign-${optionId}`,
      [optionId],
    );
    if (!result) {
      return undefined;
    }
    return {
      tallies: result.tallies,
      totalVotes: result.totalVotes,
      version: result.version,
      channelId: result.channelId,
    };
  }

  /** Apply an edit (body + edited_at) and return the updated message. */
  editMessage(messageId: string, body: string): Message | undefined {
    const message = this.findMessage(messageId);
    if (!message) {
      return undefined;
    }
    message.body = body;
    message.edited_at = new Date().toISOString();
    return message;
  }

  /** Soft-delete a message (type → deleted, body cleared). */
  deleteMessage(messageId: string): Message | undefined {
    const message = this.findMessage(messageId);
    if (!message) {
      return undefined;
    }
    message.type = "deleted";
    message.body = null;
    message.attachments = [];
    message.reaction_summary = null;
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

/** Emit a domain event onto a message's channel (drives the live store update). */
type Emit = MockEmit;

/**
 * Build an injectable fetch over the db. Routes the endpoints the playground
 * exercises (channels, messages, edit/delete, reactions, pins, attachments,
 * read); everything else returns an empty 204 so the demo never crashes on an
 * unhandled call. Mutations also `emit` the matching broadcast so the store
 * updates live exactly as a real backend's `BroadcastDomainEvents` would.
 */
function makeFetch(db: MockDb, emit: Emit): FetchLike {
  return async (rawUrl, init) => {
    const method = (init?.method ?? "GET").toUpperCase();
    const url = new URL(rawUrl);
    // Path after the `api/v1/chatom` prefix.
    const path = url.pathname.replace(/^.*\/api\/v1\/chatom/, "");

    // GET /channels
    if (method === "GET" && path === "/channels") {
      return jsonResponse(cursorPage(db.channels.map((c) => c.channel)));
    }

    // GET /channels/{id}/recovery → replacement required by channel.watch().
    const recovery = path.match(/^\/channels\/([^/]+)\/recovery$/);
    if (method === "GET" && recovery) {
      const channelId = decodeURIComponent(recovery[1]!);
      const row = db.row(channelId);
      return row
        ? jsonResponse(mockRecovery(row.channel, db.members(channelId), row.messages))
        : new Response(null, { status: 404 });
    }

    // GET /channels/{id}/messages  → newest-first
    const msgList = path.match(/^\/channels\/([^/]+)\/messages$/);
    if (method === "GET" && msgList) {
      const row = db.row(decodeURIComponent(msgList[1]!));
      const data = row ? [...row.messages].reverse() : [];
      return jsonResponse(cursorPage(data));
    }

    // POST /channels/{id}/messages → echo a server message (reconciled by cmid)
    if (method === "POST" && msgList) {
      const channelId = decodeURIComponent(msgList[1]!);
      const payload = parseBody(init);
      const body = typeof payload.body === "string" ? payload.body : "";
      const cmid =
        typeof payload.client_message_id === "string"
          ? payload.client_message_id
          : null;
      const attachments = Array.isArray(payload.attachments)
        ? (payload.attachments as Attachment[])
        : [];
      const message = db.appendOwn(channelId, body, cmid, attachments);
      return jsonResponse(message, 201);
    }

    // POST /channels/{id}/attachments → fake an uploaded binary
    const attach = path.match(/^\/channels\/([^/]+)\/attachments$/);
    if (method === "POST" && attach) {
      // A multipart form; we cannot read the Blob name reliably here, so return
      // a representative uploaded image so the composer preview + send work.
      const uploaded: Attachment = {
        type: "image",
        url: demoImage("uploaded", 200).url,
        size_bytes: 8_192,
        name: "uploaded.png",
        meta: { width: 240, height: 160 },
      };
      return jsonResponse(uploaded, 201);
    }

    // PATCH /messages/{id} → edit
    const editMatch = path.match(/^\/messages\/([^/]+)$/);
    if (method === "PATCH" && editMatch) {
      const messageId = decodeURIComponent(editMatch[1]!);
      const payload = parseBody(init);
      const body = typeof payload.body === "string" ? payload.body : "";
      const message = db.editMessage(messageId, body);
      if (message) {
        emit(message.channel_id, "chatom.message.updated", {
          id: message.id,
          channel_id: message.channel_id,
          type: message.type,
          body: message.body,
          edited_at: message.edited_at,
        });
        return jsonResponse(message);
      }
      return new Response(null, { status: 404 });
    }

    // DELETE /messages/{id} → soft delete (tombstone). The demo broadcasts a
    // `message.updated` with `type: "deleted"` so the row stays visible and
    // renders the "Message deleted" placeholder (rather than vanishing, which is
    // what a hard `message.deleted` removal would do).
    if (method === "DELETE" && editMatch) {
      const messageId = decodeURIComponent(editMatch[1]!);
      const message = db.deleteMessage(messageId);
      if (message) {
        emit(message.channel_id, "chatom.message.updated", {
          id: message.id,
          channel_id: message.channel_id,
          type: "deleted",
          body: null,
          edited_at: message.edited_at,
        });
      }
      return new Response(null, { status: 204 });
    }

    // POST / DELETE /messages/{id}/reactions
    const react = path.match(/^\/messages\/([^/]+)\/reactions$/);
    if (react) {
      const messageId = decodeURIComponent(react[1]!);
      const payload = parseBody(init);
      const emoji = typeof payload.emoji === "string" ? payload.emoji : "👍";
      const message = db.findMessage(messageId);
      if (message) {
        const event = method === "POST" ? "chatom.reaction.added" : "chatom.reaction.removed";
        emit(message.channel_id, event, {
          message_id: message.id,
          channel_id: message.channel_id,
          reactor: { type: "user", id: ME },
          emoji,
        });
      }
      return method === "POST"
        ? jsonResponse(
            {
              id: id("r"),
              message_id: messageId,
              reactor: { type: "user", id: ME },
              emoji,
              created_at: "2026-01-01T00:00:00Z",
            },
            201,
          )
        : new Response(null, { status: 204 });
    }

    // POST /messages/{message}/nodes/{instance}/actions → interactive
    // round-trip (Slice 6a/7c). The mock mutates the instance's aggregate state,
    // returns `{ data }` (the actor's projected state — source of truth for the
    // optimistic reconcile) AND emits an actor-tagged `extension.updated` echo
    // carrying the same idempotency_key, so the own-echo dedup is exercised.
    // Dispatches by `action_id`: `vote` → a chatom.poll (Slice 7c), else the
    // test.counter `increment` (Slice 6a).
    const action = path.match(/^\/messages\/([^/]+)\/nodes\/([^/]+)\/actions$/);
    if (method === "POST" && action) {
      const messageId = decodeURIComponent(action[1]!);
      const instanceId = decodeURIComponent(action[2]!);
      const payload = parseBody(init);
      const idempotencyKey =
        typeof payload.idempotency_key === "string"
          ? payload.idempotency_key
          : null;
      const actionId =
        typeof payload.action_id === "string" ? payload.action_id : "";

      // chatom.poll vote (Slice 7c). `value` is the actor's FULL new choice: a
      // single option id (single-select) or an id array (multiselect).
      if (actionId === "vote") {
        const selection = Array.isArray(payload.value)
          ? (payload.value as unknown[]).filter(
              (v): v is string => typeof v === "string",
            )
          : typeof payload.value === "string"
            ? [payload.value]
            : [];
        const next = db.votePoll(messageId, instanceId, ME, selection);
        if (next === undefined) {
          return new Response(null, { status: 404 });
        }
        // Broadcast carries ONLY the aggregate (NO per-viewer `voted`), exactly
        // like the real backend's extension.updated.
        emit(next.channelId, "chatom.extension.updated", {
          message_id: messageId,
          channel_id: next.channelId,
          instance_id: instanceId,
          type: "chatom.poll",
          version: next.version,
          data: { tallies: next.tallies, totalVotes: next.totalVotes },
          actor: { type: "user", id: ME },
          idempotency_key: idempotencyKey,
        });
        // The REST response carries the actor's OWN `voted` (known only here).
        return jsonResponse({
          data: {
            instanceId,
            tallies: next.tallies,
            totalVotes: next.totalVotes,
            voted: next.voted,
          },
        });
      }

      // test.counter increment (Slice 6a).
      const next = db.bumpCounter(messageId, instanceId);
      if (next === undefined) {
        return new Response(null, { status: 404 });
      }
      // Actor-tagged echo for everyone (the actor's own copy is deduped client-side
      // by idempotency_key). Mirrors the real `extension.updated` broadcast.
      emit(next.channelId, "chatom.extension.updated", {
        message_id: messageId,
        channel_id: next.channelId,
        instance_id: instanceId,
        type: "test.counter",
        version: next.version,
        data: next.data,
        actor: { type: "user", id: ME },
        idempotency_key: idempotencyKey,
      });
      return jsonResponse({ data: next.data });
    }

    // POST / DELETE /messages/{id}/pin → acknowledged, no store change in the demo
    if (path.match(/^\/messages\/([^/]+)\/pin$/)) {
      return method === "POST"
        ? jsonResponse({ id: id("pin") }, 201)
        : new Response(null, { status: 204 });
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
  /**
   * The channel + message id carrying the `demo-counter-1` stateful extension —
   * the target for the Slice-6b interactive demo (action endpoint + echo).
   */
  counterTarget():
    { channelId: string; messageId: string; instanceId: string } | undefined;
  /**
   * The channel + message id carrying a `chatom.poll` instance (Slice 7c) — the
   * target for the interactive poll demo (action endpoint + echo). `instanceId` is
   * the poll's instance id (e.g. `demo-poll-single-1`).
   */
  pollTarget(
    instanceId: string,
  ): { channelId: string; messageId: string; instanceId: string } | undefined;
  /**
   * The channel + message id carrying the seeded `chatom.voice-message` instance (Slice
   * 2c) — the target for the voice-player demo pane. `instanceId` is `voice-1`.
   */
  voiceTarget():
    { channelId: string; messageId: string; instanceId: string } | undefined;
  /**
   * Emit a FOREIGN actor's vote on a poll instance as an `extension.updated`
   * broadcast (the "other voter" demo) — a different `idempotency_key` so it is NOT
   * deduped and the aggregate moves live on this client.
   */
  voteOtherActor(instanceId: string, optionId: string): void;
}

const SAMPLE_INCOMING = [
  "Just pushed a fix, can you pull?",
  "What do you think about the new spacing? cc @me",
  "Heads up — standup moved to 11.",
  "Looks great on my end 🎉",
  "Did the CI go green?",
  "Sharing the build link in a sec.",
];

/** Construct the whole mock: client on the fake fetch + a connected transport. */
export function createMockChat(): MockChat {
  const db = new MockDb();
  const transport = new FakeTransport();
  const emit: Emit = (channelId, event, payload, actor) =>
    transport.emit(channelName(channelId), event, mockEvent(channelId, event, payload, actor));
  const client = new ChatomClient({
    baseUrl: "https://playground.local/api/v1/chatom",
    fetch: makeFetch(db, emit),
  });
  const chat = new ChatomChat({
    client,
    transport,
    userId: ME,
    generateId: () => id("cmid"),
  });
  chat.connect();

  function simulateIncoming(channelId: string): void {
    const peers =
      (db.row(channelId)?.channel.member_count ?? 0) > 2
        ? PEERS
        : PEERS.filter((p) =>
            db.members(channelId).some((m) => m.member.type === "user" && m.member.id === p.id),
          );
    const peer = (peers[Math.floor(Math.random() * peers.length)] ?? PEERS[0])!;
    const body =
      SAMPLE_INCOMING[Math.floor(Math.random() * SAMPLE_INCOMING.length)]!;
    const message = db.appendIncoming(channelId, peer.id, body);
    // Drive the same path a real broadcast would: the transport event updates
    // the store live (the channel must be watched for the subscription to exist).
    emit(channelId, "chatom.message.created", {
      id: message.id,
      channel_id: message.channel_id,
      sender: message.sender,
      type: message.type,
      body: message.body,
      client_message_id: message.client_message_id,
    }, message.sender);
  }

  function preloadRosters(): void {
    for (const channelId of db.channelIds()) {
      chat.store.upsertMembers(
        channelId,
        db.members(channelId),
      );
      chat.store.applyMessageRead(channelId, ME, undefined, db.unreadCount(channelId));
    }
  }

  /** Locate the channel + message carrying a given extension `instanceId`. */
  function findInstanceTarget(
    instanceId: string,
  ): { channelId: string; messageId: string; instanceId: string } | undefined {
    for (const row of db.channels) {
      for (const message of row.messages) {
        const entry = message.nodes?.find((e) => e.instanceId === instanceId);
        if (entry) {
          return {
            channelId: message.channel_id,
            messageId: message.id,
            instanceId: entry.instanceId,
          };
        }
      }
    }
    return undefined;
  }

  function counterTarget():
    { channelId: string; messageId: string; instanceId: string } | undefined {
    return findInstanceTarget("demo-counter-1");
  }

  function pollTarget(
    instanceId: string,
  ): { channelId: string; messageId: string; instanceId: string } | undefined {
    return findInstanceTarget(instanceId);
  }

  /**
   * Locate the seeded voice message by scanning message documents for a
   * `chatom.voice-message` extension node (Slice 2c). Unlike poll/counter, the voice
   * instance is render-only with NO `nodes[]` companion (it reads from
   * `attachments[]`), so we match on the document node's `instanceId` instead.
   */
  function voiceTarget():
    { channelId: string; messageId: string; instanceId: string } | undefined {
    for (const row of db.channels) {
      for (const message of row.messages) {
        const nodes = message.content?.content;
        if (!Array.isArray(nodes)) {
          continue;
        }
        for (const node of nodes) {
          const attrs = (node as { attrs?: Record<string, unknown> }).attrs;
          if (
            attrs?.ext === "chatom.voice-message" &&
            typeof attrs.instanceId === "string"
          ) {
            return {
              channelId: message.channel_id,
              messageId: message.id,
              instanceId: attrs.instanceId,
            };
          }
        }
      }
    }
    return undefined;
  }

  function voteOtherActor(instanceId: string, optionId: string): void {
    const target = findInstanceTarget(instanceId);
    if (!target) {
      return;
    }
    const next = db.voteForeign(target.messageId, instanceId, optionId);
    if (!next) {
      return;
    }
    // A foreign extension.updated (different idempotency_key) — NOT deduped, so the
    // aggregate moves live on this client, proving multi-client convergence.
    const actor = { type: "user", id: `u-foreign-${optionId}` };
    emit(target.channelId, "chatom.extension.updated", {
      message_id: target.messageId,
      channel_id: target.channelId,
      instance_id: instanceId,
      type: "chatom.poll",
      version: next.version,
      data: { tallies: next.tallies, totalVotes: next.totalVotes },
      actor,
      idempotency_key: `foreign-poll-${next.version}`,
    }, actor);
  }

  return {
    chat,
    db,
    simulateIncoming,
    preloadRosters,
    counterTarget,
    pollTarget,
    voiceTarget,
    voteOtherActor,
  };
}
