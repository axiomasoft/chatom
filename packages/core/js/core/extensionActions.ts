/**
 * Optimistic extension actions — the interactive round-trip
 * for a stateful extension instance, the same reconcile discipline as the
 * optimistic message send.
 *
 * Flow (mirrors {@link sendOptimistic}):
 *   1. Generate a stable `idempotencyKey` for this user-initiated attempt (the
 *      core dedups on it) and record it on the store as "mine".
 *   2. Apply the action OPTIMISTICALLY to the message's resolved `nodes[]`
 *      entry so the UI reflects it instantly — the `optimistic(prev) → next data`
 *      reducer the caller supplies decides the local change.
 *   3. POST via `client.nodes.action`, serializing writes to the same instance.
 *   4a. On the `{ data }` response → reconcile: replace the instance's `data`
 *       with the ACTOR's projected state (server truth).
 *   4b. The actor-tagged `extension.updated` broadcast for the SAME
 *       `idempotencyKey` is SKIPPED by the realtime bridge (own-echo dedup, see
 *       `ChatomStore.isOwnExtensionAction`), so the actor never double-applies its
 *       own echo; every OTHER actor's update is applied as the aggregate moves.
 *   4c. On error → roll back this action and rethrow. Pending optimistic reducers
 *       are replayed over the latest committed data after each result.
 */

import type { ChatomClient } from "./client.js";
import type { ChatomStore } from "./store.js";
import type { ChannelId, MessageExtension, MessageId } from "./types.js";

/** A monotonic-ish idempotency-key generator (one per user-initiated attempt). */
export type IdempotencyKeyFactory = () => string;

/**
 * The default idempotency-key generator (`crypto.randomUUID` when present). Same
 * shape as {@link defaultClientMessageId} — a stable id per attempt.
 */
export const defaultIdempotencyKey: IdempotencyKeyFactory = () => {
  const c = (globalThis as { crypto?: { randomUUID?: () => string } }).crypto;
  if (c?.randomUUID) {
    return c.randomUUID();
  }
  return `idmp_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 10)}`;
};

/** Options for {@link dispatchExtensionAction}. */
export interface ExtensionActionOptions {
  /** The action the kind's handler routes on (e.g. `vote`, `increment`). */
  actionId: string;
  /** The action's value (kind-specific). */
  value?: unknown;
  /**
   * Compute the OPTIMISTIC next `data` from the current resolved `data` (the
   * instance's pre-action state — `{}` when no prior state). Pure: returns the
   * new aggregate `data` to show immediately; reconciled away by the server's
   * projected state on success, reverted on failure. May be replayed when an
   * earlier queued action settles.
   */
  optimistic?: (current: Record<string, unknown>) => Record<string, unknown>;
  /** Supply/override the idempotency key (else generated). */
  idempotencyKey?: string;
  /** Override the id factory (tests). */
  generateId?: IdempotencyKeyFactory;
  /** Space override threaded into the REST call. */
  space?: string;
}

/** Result handle of an optimistic action. */
export interface ExtensionActionDispatch {
  /** The idempotency key used (recorded on the store for own-echo dedup). */
  idempotencyKey: string;
  /** Resolves with the actor's projected `data` once the POST returns (or rejects). */
  result: Promise<Record<string, unknown>>;
}

interface ActionQueue {
  data: Record<string, unknown>;
  version: number;
  pending: ExtensionActionOptions["optimistic"][];
  tail: Promise<void>;
}

const actionQueues = new WeakMap<ChatomStore, Map<string, ActionQueue>>();

/**
 * Dispatch optimistically, serialize writes to the instance, and reconcile each
 * result while retaining later optimistic actions. Shared by both UI adapters.
 */
export function dispatchExtensionAction(
  client: ChatomClient,
  store: ChatomStore,
  channelId: ChannelId,
  messageId: MessageId,
  instanceId: string,
  options: ExtensionActionOptions,
): ExtensionActionDispatch {
  const generate = options.generateId ?? defaultIdempotencyKey;
  const idempotencyKey = options.idempotencyKey ?? generate();
  const { optimistic } = options;
  const input = { actionId: options.actionId, value: options.value, idempotencyKey };
  const space = options.space !== undefined ? { space: options.space } : {};
  const before = findExtension(store, channelId, messageId, instanceId);
  const currentData = before?.data ?? {};
  const optimisticData = optimistic?.(currentData);
  const queues = actionQueues.get(store) ?? new Map<string, ActionQueue>();
  actionQueues.set(store, queues);
  const key = `${channelId}\0${messageId}\0${instanceId}`;
  const queue = queues.get(key) ?? {
    data: currentData,
    version: before?.version ?? 0,
    pending: [],
    tail: Promise.resolve(),
  };
  queues.set(key, queue);
  queue.pending.push(optimistic);
  store.markOwnExtensionAction(idempotencyKey);

  const apply = (data: Record<string, unknown>, version: number) => {
    store.applyExtensionUpdated({
      channelId, messageId, instanceId, version, data,
      ...(before?.type !== undefined ? { type: before.type } : {}),
      ...(before?.fallbackText !== undefined ? { fallbackText: before.fallbackText } : {}),
    });
  };
  const settle = (data?: Record<string, unknown>) => {
    queue.pending.shift();
    if (data !== undefined) {
      queue.data = data;
      queue.version = (findExtension(store, channelId, messageId, instanceId)?.version ?? queue.version) + 1;
    }
    if (data !== undefined || optimistic !== undefined) {
      // Keep later clicks visible, rebasing them on this commit or rollback.
      let projected = queue.data;
      let version = queue.version;
      for (const reducer of queue.pending) {
        if (reducer !== undefined) {
          projected = reducer(projected);
          version += 1;
        }
      }
      apply(projected, version);
    }
    if (queue.pending.length === 0) queues.delete(key);
  };

  // HTTP requests for an instance must commit in click order. A request-generation
  // fence alone cannot distinguish a late old snapshot from a later server commit.
  const request = queue.tail.then(() => {
    // A long queue may outlive the bounded completed-echo cache.
    store.markOwnExtensionAction(idempotencyKey);
    return client.nodes.action(messageId, instanceId, input, space);
  });
  const result = request.then((response) => {
    const data = Object.fromEntries(Object.entries(response.data ?? {}));
    settle(data);
    return data;
  }, (error: unknown) => {
    settle();
    throw error;
  });
  // A failed action releases the next write while preserving its own rejected result.
  queue.tail = result.then(() => undefined, () => undefined);
  if (optimisticData !== undefined) apply(optimisticData, (before?.version ?? 0) + 1);
  return { idempotencyKey, result };
}

/** Find one resolved extension entry on a stored message, or `undefined`. */
function findExtension(
  store: ChatomStore,
  channelId: ChannelId,
  messageId: MessageId,
  instanceId: string,
): MessageExtension | undefined {
  const message = store.snapshot().messages[channelId]?.[messageId];
  return message?.nodes.find((e) => e.instanceId === instanceId);
}
