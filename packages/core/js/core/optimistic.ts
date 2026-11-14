/**
 * Optimistic send + reconnect reconciliation.
 *
 * Optimistic send flow:
 *   1. Generate a `client_message_id` (the core dedups on it).
 *   2. Insert a local placeholder message with `_local.status = 'pending'` so the
 *      UI shows it instantly.
 *   3. POST via `ChatomClient.messages.send`.
 *   4a. On 201 → reconcile: replace the placeholder with the server message.
 *   4b. On a `message.created` broadcast carrying the same `client_message_id`
 *       (which may arrive *before* the 201) → the realtime bridge reconciles by
 *       client id; the 201 path then merges idempotently. No duplicate row.
 *   4c. On error → mark the placeholder `failed`; expose a `retry`.
 *
 * Reconnect flow: an exponential backoff scheduler (1→2→4…→cap) plus a
 * reconcile hook that reloads the freshest history page after a gap and merges
 * it (dedup by server id) so events missed during the disconnect are recovered.
 */

import type { ChatomClient } from "./client.js";
import type { ChannelId, Message, SendMessageInput } from "./types.js";
import type { ChatomStore, StoredMessage } from "./store.js";

/** A monotonic-ish client message id generator. */
export type ClientMessageIdFactory = () => string;

/** The default `client_message_id` generator (`crypto.randomUUID` when present). */
export const defaultClientMessageId: ClientMessageIdFactory = () => {
  const c = (globalThis as { crypto?: { randomUUID?: () => string } }).crypto;
  if (c?.randomUUID) {
    return c.randomUUID();
  }
  return `cmid_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 10)}`;
};

/** A pending/settled optimistic send handle. */
export interface OptimisticSend {
  /** The locally-generated `client_message_id`. */
  clientMessageId: string;
  /** The placeholder message id (equals `clientMessageId` until the server id lands). */
  localId: string;
  /** Resolves with the server {@link Message} once the 201 returns. */
  result: Promise<Message>;
}

/** Options for {@link sendOptimistic}. */
export interface SendOptimisticOptions {
  /** The acting user's id, used to author the optimistic placeholder. */
  senderId: string;
  /** Override the id factory (tests). */
  generateId?: ClientMessageIdFactory;
  /** Space override threaded into the REST call. */
  space?: string;
}

/**
 * Send a message optimistically. Inserts a pending placeholder immediately and
 * returns a handle whose `result` settles with the server message (or rejects).
 * Reconcile-by-`client_message_id` makes this safe against the broadcast racing
 * the HTTP response.
 */
export function sendOptimistic(
  client: ChatomClient,
  store: ChatomStore,
  channelId: ChannelId,
  input: SendMessageInput,
  options: SendOptimisticOptions,
): OptimisticSend {
  const generate = options.generateId ?? defaultClientMessageId;
  const clientMessageId = input.client_message_id ?? generate();
  const localId = clientMessageId;

  const body: SendMessageInput = {
    ...input,
    client_message_id: clientMessageId,
  };
  let json: string;
  try {
    // Keep the same JSON values even if the caller edits its draft during auth/transport IO.
    json = JSON.stringify(body);
  } catch (error) {
    const safeInput = { ...input };
    delete safeInput.extra_data;
    const failedPlaceholder = buildPlaceholder({
      localId,
      clientMessageId,
      channelId,
      senderId: options.senderId,
      input: safeInput,
    });
    store.insertOptimistic(failedPlaceholder);
    store.markMessageFailed(channelId, localId);
    return { clientMessageId, localId, result: Promise.reject(error instanceof Error ? error : new Error("Unable to serialize outgoing message.", { cause: error })) };
  }
  const detached = JSON.parse(json) as SendMessageInput;
  const placeholder = buildPlaceholder({
    localId,
    clientMessageId,
    channelId,
    senderId: options.senderId,
    input: detached,
  });
  const space = client.context.space(options.space);
  placeholder._local = {
    status: "pending", clientMessageId,
    request: { body: json, ...(space !== undefined ? { space } : {}) },
  };
  store.insertOptimistic(placeholder);
  const sendOptions =
    space !== undefined ? { space } : {};

  const result = client.messages
    .send(channelId, detached, sendOptions)
    .then((server) => {
      // 201 → settle. reconcileMessage drops the placeholder (its id == localId,
      // server.id differs) and inserts the server row; if the broadcast already
      // reconciled, this merges idempotently on the server id. A 2xx with an
      // empty/non-JSON body yields `undefined` here (e.g. a stubbed transport):
      // the optimistic row stays pending and is reconciled by the
      // `message.created` broadcast's `client_message_id` — never a crash.
      const settled = markSettled(server, clientMessageId);
      if (settled !== undefined) {
        store.reconcileMessage(channelId, settled);
      }
      return server;
    })
    .catch((error: unknown) => {
      store.markMessageFailed(channelId, localId);
      throw error;
    });

  return { clientMessageId, localId, result };
}

/**
 * Retry a failed optimistic message: flip it back to pending and re-send. The
 * original `client_message_id` is reused so the core's idempotency collapses any
 * duplicate that the first attempt may have actually persisted.
 * Returns `undefined` for an older local row without its exact request, or a different
 * query space. Missing fields are never reconstructed from the displayed message.
 */
export function retryOptimistic(
  client: ChatomClient,
  store: ChatomStore,
  channelId: ChannelId,
  localId: string,
  options: SendOptimisticOptions,
): OptimisticSend | undefined {
  const existing = store
    .messages(channelId)
    .find((m) => m.id === localId && m._local?.status === "failed");
  if (!existing) {
    return undefined;
  }

  const clientMessageId = existing._local?.clientMessageId ?? localId;
  const request = existing._local?.request;
  const clientSpace = client.context.space(undefined);
  // Older placeholders do not record omitted fields. Guessing from the display row changes the key's payload.
  if (
    request === undefined ||
    (options.space !== undefined && options.space !== request.space) ||
    (clientSpace !== undefined && clientSpace !== request.space)
  ) {
    return undefined;
  }
  let parsed: unknown;
  try {
    parsed = JSON.parse(request.body);
  } catch {
    return undefined;
  }
  if (parsed === null || typeof parsed !== "object" || Array.isArray(parsed)
    || !("client_message_id" in parsed) || parsed.client_message_id !== clientMessageId) return undefined;
  const body = parsed as SendMessageInput;
  // Re-insert as pending (same id/order).
  store.insertOptimistic({
    ...existing,
    _local: { status: "pending", clientMessageId, request },
  });

  const sendOptions =
    request.space !== undefined ? { space: request.space } : {};

  const result = client.messages
    .send(channelId, body, sendOptions)
    .then((server) => {
      const settled = markSettled(server, clientMessageId);
      if (settled !== undefined) {
        store.reconcileMessage(channelId, settled);
      }
      return server;
    })
    .catch((error: unknown) => {
      store.markMessageFailed(channelId, localId);
      throw error;
    });

  return { clientMessageId, localId, result };
}

// ---------------------------------------------------------------------------
// Reconnect backoff
// ---------------------------------------------------------------------------

/** Backoff configuration for {@link BackoffScheduler}. */
export interface BackoffOptions {
  /** First delay in ms (default 1000). */
  initialDelay?: number;
  /** Multiplier per attempt (default 2). */
  factor?: number;
  /** Maximum delay in ms (default 30000). */
  maxDelay?: number;
  /** ±jitter fraction of the delay, 0..1 (default 0 — deterministic). */
  jitter?: number;
  /** Injectable timer (tests). Defaults to `setTimeout`/`clearTimeout`. */
  setTimeoutFn?: (cb: () => void, ms: number) => unknown;
  clearTimeoutFn?: (handle: unknown) => void;
}

/**
 * Exponential-backoff scheduler for reconnect attempts. Pure scheduling — the
 * caller supplies the action and resets it on success. Deterministic when
 * `jitter` is 0 and a fake timer is injected, which is how the tests drive it.
 */
export class BackoffScheduler {
  private readonly initialDelay: number;
  private readonly factor: number;
  private readonly maxDelay: number;
  private readonly jitter: number;
  private readonly setTimeoutFn: (cb: () => void, ms: number) => unknown;
  private readonly clearTimeoutFn: (handle: unknown) => void;

  private attempt = 0;
  private handle: unknown = undefined;

  constructor(options: BackoffOptions = {}) {
    this.initialDelay = options.initialDelay ?? 1000;
    this.factor = options.factor ?? 2;
    this.maxDelay = options.maxDelay ?? 30000;
    this.jitter = options.jitter ?? 0;
    this.setTimeoutFn =
      options.setTimeoutFn ?? ((cb, ms) => setTimeout(cb, ms));
    this.clearTimeoutFn =
      options.clearTimeoutFn ?? ((handle) => { clearTimeout(handle as never); });
  }

  /** The delay (ms) the next scheduled attempt will wait. */
  nextDelay(): number {
    const raw = this.initialDelay * this.factor ** this.attempt;
    const capped = Math.min(raw, this.maxDelay);
    if (this.jitter <= 0) {
      return capped;
    }
    const span = capped * this.jitter;
    return capped - span + Math.random() * 2 * span;
  }

  /** How many attempts have been scheduled since the last reset. */
  attempts(): number {
    return this.attempt;
  }

  /** Schedule `action` after the current backoff delay, then advance the delay. */
  schedule(action: () => void): void {
    this.cancel();
    const delay = this.nextDelay();
    this.attempt += 1;
    this.handle = this.setTimeoutFn(() => {
      this.handle = undefined;
      action();
    }, delay);
  }

  /** Cancel a pending scheduled attempt. */
  cancel(): void {
    if (this.handle !== undefined) {
      this.clearTimeoutFn(this.handle);
      this.handle = undefined;
    }
  }

  /** Reset the backoff to its initial delay (call after a successful connect). */
  reset(): void {
    this.cancel();
    this.attempt = 0;
  }
}

/**
 * Reconcile a channel after a reconnect: fetch the freshest history page and
 * merge it into the store (dedup by server id), so messages broadcast during the
 * disconnect gap are recovered. Returns the cursor for the next older page.
 */
export async function reconcileChannelAfterReconnect(
  client: ChatomClient,
  store: ChatomStore,
  channelId: ChannelId,
  options: { limit?: number; space?: string } = {},
): Promise<void> {
  const page = await client.messages.list(channelId, {
    ...(options.limit !== undefined ? { limit: options.limit } : {}),
    ...(options.space !== undefined ? { space: options.space } : {}),
  });
  // upsertMessages merges by id, so already-present rows are untouched and
  // anything missed during the gap is filled in.
  store.upsertMessages(channelId, page.data);
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function buildPlaceholder(args: {
  localId: string;
  clientMessageId: string;
  channelId: ChannelId;
  senderId: string;
  input: SendMessageInput;
}): StoredMessage {
  return {
    content: null,
    nodes: [],
    position: 0,
    revision: 1,
    viewer_state: null,

    id: args.localId,
    channel_id: args.channelId,
    sender: { type: "user", id: args.senderId },
    type: args.input.type ?? "regular",
    status: "sending",
    body: args.input.body ?? null,
    silent: args.input.silent ?? false,
    reply_to_id: args.input.reply_to_id ?? null,
    parent_id: args.input.parent_id ?? null,
    reaction_summary: null,
    client_message_id: args.clientMessageId,
    extra_data: args.input.extra_data ?? null,
    edited_at: null,
    // No created_at → sorts to the front (newest) until the server timestamp lands.
    created_at: null,
    updated_at: null,
    extra: null,
    _local: { status: "pending", clientMessageId: args.clientMessageId },
  };
}

/**
 * Tag the server message with its client id so reconcile can find the pending
 * row. Guards a `null`/`undefined` server (a 2xx with an empty/non-JSON body):
 * returns `undefined` so the caller skips the reconcile and lets the
 * `message.created` broadcast (which now carries `client_message_id`) settle the
 * placeholder by client id — never reading `client_message_id` off `undefined`.
 */
function markSettled(
  server: Message | undefined,
  clientMessageId: string,
): Message | undefined {
  if (server === undefined) {
    return undefined;
  }
  if (server.client_message_id) {
    return server;
  }
  return { ...server, client_message_id: clientMessageId };
}
