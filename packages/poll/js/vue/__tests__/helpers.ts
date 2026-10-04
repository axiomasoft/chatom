/**
 * Test harness for `@axiomasoft/chatom-poll/vue` — mirrors the `@axiomasoft/chatom/vue` setup: an injectable
 * `fetch` + `FakeTransport` so renderer tests drive a REAL `ChatomChat` (no network,
 * no WebSocket) through the actual optimistic → POST → reconcile → dedup machinery
 * in `@axiomasoft/chatom`. The poll renderer is a thin layer over that, so the tests
 * exercise the shipped SDK, not a fork.
 */

import {
  ChatomChat,
  ChatomClient,
  FakeTransport,
  type FetchLike,
  type Message,
  type MessageExtension,
} from "@axiomasoft/chatom";

export const BASE = "https://app.test/api/v1/chatom";

/** A queued response the fake fetch returns, in order. */
export interface QueuedResponse {
  status?: number;
  json?: unknown;
}

export interface CapturedRequest {
  url: string;
  method: string;
  body: Record<string, unknown>;
}

export interface FakeFetch {
  fetch: FetchLike;
  calls: CapturedRequest[];
}

/** An empty Laravel cursor page (the benign default for incidental GETs). */
function emptyPage(): unknown {
  return {
    data: [],
    links: { first: null, last: null, prev: null, next: null },
    meta: { path: "", per_page: 50, next_cursor: null, prev_cursor: null },
  };
}

/**
 * Build an injectable fetch. The queued `responses` are the EXTENSION-ACTION POST
 * responses, consumed in order ONLY for `/nodes/{id}/actions` calls — so they
 * are not stolen by the incidental GETs a real `useMessages`/channel-watch fires
 * (channel list, message history). All other calls return a benign empty page /
 * 204 so the chat never crashes on an unhandled route. Every call is captured.
 */
export function makeFetch(responses: QueuedResponse[]): FakeFetch {
  const calls: CapturedRequest[] = [];
  let index = 0;

  const fetch: FetchLike =  (url, init) => {

    let body: Record<string, unknown> = {};
    if (typeof init?.body === "string") {
      try {
        body = JSON.parse(init.body) as Record<string, unknown>;
      } catch {
        body = {};
      }
    }
    const method = (init?.method ?? "GET").toUpperCase();
    calls.push({ url, method, body });

    const isAction = /\/nodes\/[^/]+\/actions(\?|$)/.test(url);
    if (isAction && method === "POST") {
      const queued = responses[index] ?? {};
      index += 1;
      const status = queued.status ?? 200;
      const text = queued.json !== undefined ? JSON.stringify(queued.json) : "";
      return Promise.resolve(new Response(text === "" ? null : text, {
        status,
        headers: { "Content-Type": "application/json" },
      }));
    }

    // Incidental GETs (channel list, message history) → benign empty page.
    return Promise.resolve(new Response(JSON.stringify(emptyPage()), {
      status: 200,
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
    ...(options.generateId !== undefined
      ? { generateId: options.generateId }
      : {}),
  });
  chat.connect();
  return { chat, transport };
}

/** A resolved poll aggregate companion (Slice 4 shape) for `instanceId`. */
export function pollExtension(
  instanceId: string,
  data: Record<string, unknown>,
): MessageExtension {
  return {
    status: "ok",
    reason: null,
    type: "chatom.poll",
    version: 1,
    instanceId,
    fallbackText: "📊 Poll",
    data,
  };
}

/** Flush pending microtasks/timers so async store updates settle. */
export function flush(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, 0));
}
