/**
 * Test harness for `@axiomasoft/chatom/vue` — mirrors the `@axiomasoft/chatom` test setup
 * (injectable `fetch` + `FakeTransport`), so component/composable tests drive a
 * real `ChatomChat` with no network and no WebSocket.
 */

import {
  ChatomChat,
  ChatomClient,
  FakeTransport,
  type FetchLike,
  type Message,
  type RecoverySnapshot,
} from "@axiomasoft/chatom";

export const BASE = "https://app.test/api/v1/chatom";

/** A queued response the fake fetch returns, in order. */
export interface QueuedResponse {
  status?: number;
  json?: unknown;
}

interface CapturedRequest {
  url: string;
  method: string;
  body?: BodyInit | null | undefined;
}

export interface FakeFetch {
  fetch: FetchLike;
  calls: CapturedRequest[];
}

/** Build an injectable fetch returning queued responses in order. */
export function makeFetch(responses: QueuedResponse[]): FakeFetch {
  const calls: CapturedRequest[] = [];
  let index = 0;

  const fetch: FetchLike =  (url, init) => {

    calls.push({ url, method: init?.method ?? "GET", body: init?.body });
    const queued = responses[index] ?? {};
    index += 1;
    const status = queued.status ?? 200;
    const text = queued.json !== undefined ? JSON.stringify(queued.json) : "";
    return Promise.resolve(new Response(text === "" ? null : text, {
      status,
      headers: { "Content-Type": "application/json" },
    }));
  };

  return { fetch, calls };
}

/** A full server `Message` with sensible defaults; override what a test needs. */
export function serverMessage(
  over: Partial<Message> & Pick<Message, "id">,
): Message {
  return {
    content: null,
    nodes: [],
    position: 0,
    viewer_state: null,

    channel_id: "c",
    sender: { type: "user", id: "42" },
    type: "regular",
    status: "sent",
    revision: 1,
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

/** A Laravel cursor page wrapper around message data. */
export function page(data: Message[], nextCursor: string | null = null) {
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

/** The authorized first-page replacement returned by channel recovery. */
export function recovery(
  messages: Message[],
  nextCursor: string | null = null,
  channelId: string = messages[0]?.channel_id ?? "c",
): RecoverySnapshot {
  return {
    disposition: "replace",
    reason: null,
    schema: 1,
    checkpoint_verdict: "issued",
    checkpoint: `checkpoint-${channelId}`,
    replacement: [
      "channel",
      "members",
      "messages",
      "reactions",
      "pins",
      "nodes",
      "viewer",
    ],
    history_continuation: nextCursor,
    history_cursor: nextCursor,
    viewer: { last_read_position: null },
    channel: {
      ...channelRecord(channelId),
      type: "messaging",
      revision: 1,
    } as RecoverySnapshot["channel"],
    members: [],
    removed_members: [],
    messages: messages.map((message, index) => ({
      nodes: [],
      viewer_state: null,

      id: message.id,
      channel_id: channelId,
      sender: message.sender,
      type: message.type,
      status: message.status,
      position: messages.length - index,
      revision: message.revision,
      visible: true,
      deleted: false,
      body: message.body,
      content: message.content ?? null,
      created_at: message.created_at,
      updated_at: message.updated_at,
      edited_at: message.edited_at,
      silent: message.silent,
      reply_to_id: message.reply_to_id,
      parent_id: message.parent_id,
      client_message_id: message.client_message_id,
      extra_data: message.extra_data,
    })),
    reactions: [],
    pins: [],
    nodes: [],
    high_position: messages.length,
    core_only: true,
  };
}

/** A channel page wrapper (for `channels.watch`). */
export function channelPage(channels: Record<string, unknown>[]) {
  return {
    data: channels,
    links: { first: null, last: null, prev: null, next: null },
    meta: { path: "", per_page: 50, next_cursor: null, prev_cursor: null },
  };
}

/** A minimal `Channel`-shaped record for `channels.watch` responses. */
export function channelRecord(
  id: string,
  name: string | null = null,
): Record<string, unknown> {
  return {
    locked_at: null,
    title: null,

    id,
    type: "group",
    name,
    frozen: false,
    member_count: 1,
    settings: null,
    extra_data: null,
    last_message_at: null,
    archived_at: null,
    created_at: "2026-01-01T00:00:00Z",
    updated_at: "2026-01-01T00:00:00Z",
  };
}

/** Wire a `ChatomChat` on the given fetch + a fresh `FakeTransport`, connected. */
export function makeChat(
  fetch: FetchLike,
  options: { userId?: string; actor?: { type: string; id: string }; actorType?: string; generateId?: () => string } = {},
): { chat: ChatomChat; transport: FakeTransport } {
  const client = new ChatomClient({ baseUrl: BASE, fetch });
  const transport = new FakeTransport();
  const chat = new ChatomChat({
    client,
    transport,
    ...(options.userId !== undefined ? { userId: options.userId } : {}),
    ...(options.actor !== undefined ? { actor: options.actor } : {}),
    ...(options.actorType !== undefined ? { actorType: options.actorType } : {}),
    ...(options.generateId !== undefined
      ? { generateId: options.generateId }
      : {}),
  });
  chat.connect();
  return { chat, transport };
}

/** Flush pending microtasks/timers so async store updates settle. */
export function flush(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, 0));
}
