/**
 * Test harness for `@axiomasoft/chatom-attachments/vue`: an injectable `fetch` + `FakeTransport`, so the
 * tests drive a real `ChatomChat` and the real core `MessageInput` / `MessageItem` slots, with no network.
 */

import {
  ChatomChat,
  ChatomClient,
  FakeTransport,
  type FetchLike,
  type Message,
} from "@axiomasoft/chatom";

const BASE = "https://app.test/api/v1/chatom";

/** A queued response the fake fetch returns, in order. */
interface QueuedResponse {
  status?: number;
  json?: unknown;
}

interface CapturedRequest {
  url: string;
  method: string;
  body?: BodyInit | null | undefined;
}

interface FakeFetch {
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

/** Flush pending microtasks/timers so async store updates settle. */
export function flush(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, 0));
}
