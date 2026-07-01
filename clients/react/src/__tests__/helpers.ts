/**
 * Test harness for `@chatom/react` — mirrors the `@chatom/client` / `@chatom/vue`
 * test setup (injectable `fetch` + `FakeTransport`), so component/hook tests
 * drive a real `ChatomChat` with no network and no WebSocket.
 */

import {
  ChatomChat,
  ChatomClient,
  FakeTransport,
  type FetchLike,
  type Message,
} from "@chatom/client";

export const BASE = "https://app.test/api/v1/chatom";

/** A queued response the fake fetch returns, in order. */
export interface QueuedResponse {
  status?: number;
  json?: unknown;
}

export interface CapturedRequest {
  url: string;
  method: string;
}

export interface FakeFetch {
  fetch: FetchLike;
  calls: CapturedRequest[];
}

/** Build an injectable fetch returning queued responses in order. */
export function makeFetch(responses: QueuedResponse[]): FakeFetch {
  const calls: CapturedRequest[] = [];
  let index = 0;

  const fetch: FetchLike = async (url, init) => {
    calls.push({ url, method: init?.method ?? "GET" });
    const queued = responses[index] ?? {};
    index += 1;
    const status = queued.status ?? 200;
    const text = queued.json !== undefined ? JSON.stringify(queued.json) : "";
    return new Response(text === "" ? null : text, {
      status,
      headers: { "Content-Type": "application/json" },
    });
  };

  return { fetch, calls };
}

/** A full server `Message` with sensible defaults; override what a test needs. */
export function serverMessage(
  over: Partial<Message> & Pick<Message, "id">,
): Message {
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

/** A Laravel cursor page wrapper around message data. */
export function page(data: Message[], nextCursor: string | null = null) {
  return {
    data,
    links: { first: null, last: null, prev: null, next: nextCursor },
    meta: { path: "", per_page: 50, next_cursor: nextCursor, prev_cursor: null },
  };
}

/** A channel page wrapper (for `channels.watch`). */
export function channelPage(channels: Array<Record<string, unknown>>) {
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
    id,
    type: "group",
    name,
    frozen: false,
    member_count: 1,
    settings: null,
    extra_data: null,
    last_message_at: null,
    archived_at: null,
    created_at: null,
    updated_at: null,
  };
}

/** Wire a `ChatomChat` on the given fetch + a fresh `FakeTransport`, connected. */
export function makeChat(
  fetch: FetchLike,
  options: { userId?: string; generateId?: () => string } = {},
): { chat: ChatomChat; transport: FakeTransport } {
  const client = new ChatomClient({ baseUrl: BASE, fetch });
  const transport = new FakeTransport();
  const chat = new ChatomChat({
    client,
    transport,
    ...(options.userId !== undefined ? { userId: options.userId } : {}),
    ...(options.generateId !== undefined ? { generateId: options.generateId } : {}),
  });
  chat.connect();
  return { chat, transport };
}

/** Flush pending microtasks/timers so async store updates settle. */
export function flush(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, 0));
}
