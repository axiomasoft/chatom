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
 *   3. POST via `client.nodes.action`.
 *   4a. On the `{ data }` response → reconcile: replace the instance's `data`
 *       with the ACTOR's projected state (server truth).
 *   4b. The actor-tagged `extension.updated` broadcast for the SAME
 *       `idempotencyKey` is SKIPPED by the realtime bridge (own-echo dedup, see
 *       `ChatomStore.isOwnExtensionAction`), so the actor never double-applies its
 *       own echo; every OTHER actor's update is applied as the aggregate moves.
 *   4c. On error → REVERT to the pre-action `data` (and version) and rethrow.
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
   * projected state on success, reverted on failure.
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

/**
 * Dispatch an action optimistically against the store, then POST and
 * reconcile from the server's projected state; revert on failure. Framework-
 * agnostic — the Vue `useExtensionAction` composable wraps this, it does not
 * re-implement it.
 */
const actionAttempts = new WeakMap<ChatomStore, Map<string, number>>();

function beginAttempt(
  store: ChatomStore,
  channelId: ChannelId,
  messageId: MessageId,
  instanceId: string,
): () => boolean {
  const key = `${channelId}\0${messageId}\0${instanceId}`;
  const attempts = actionAttempts.get(store) ?? new Map<string, number>();
  actionAttempts.set(store, attempts);
  const attempt = (attempts.get(key) ?? 0) + 1;
  attempts.set(key, attempt);

  return () => attempts.get(key) === attempt;
}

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

  // Snapshot the instance's pre-action entry so we can revert on failure and
  // feed the optimistic reducer the current resolved data.
  const before = findExtension(store, channelId, messageId, instanceId);
  const currentData = before?.data ?? {};
  const current = beginAttempt(store, channelId, messageId, instanceId);

  // Remember this key as ours BEFORE the POST so the actor-tagged echo — which
  // can race ahead of the HTTP response — is deduped the moment it arrives.
  store.markOwnExtensionAction(idempotencyKey);

  // Optimistic apply: bump version so the UI reflects the change instantly.
  if (options.optimistic) {
    const optimisticData = options.optimistic(currentData);
    store.applyExtensionUpdated({
      channelId,
      messageId,
      instanceId,
      version: (before?.version ?? 0) + 1,
      data: optimisticData,
      ...(before?.type !== undefined ? { type: before.type } : {}),
      ...(before?.fallbackText !== undefined
        ? { fallbackText: before.fallbackText }
        : {}),
    });
  }

  const spaceOpts = options.space !== undefined ? { space: options.space } : {};

  const result = client.nodes
    .action(
      messageId,
      instanceId,
      {
        actionId: options.actionId,
        value: options.value,
        idempotencyKey,
      },
      spaceOpts,
    )
    .then((response) => {
      // A newer click owns the instance. Applying this response would undo it.
      if (!current()) {
        return {};
      }
      // Reconcile from the actor's projected state (source of truth). Reuse the
      // current entry's version+1 (or the server's, if it ever ships one).
      const at = findExtension(store, channelId, messageId, instanceId);
      store.applyExtensionUpdated({
        channelId,
        messageId,
        instanceId,
        version: (at?.version ?? before?.version ?? 0) + 1,
        data: Object.fromEntries(Object.entries(response.data ?? {})),
        ...(before?.type !== undefined ? { type: before.type } : {}),
        ...(before?.fallbackText !== undefined
          ? { fallbackText: before.fallbackText }
          : {}),
      });
      return Object.fromEntries(Object.entries(response.data ?? {}));
    })
    .catch((error: unknown) => {
      if (!current()) {
        return {};
      }
      // Revert the optimistic change to the pre-action data + version.
      if (options.optimistic) {
        store.applyExtensionUpdated({
          channelId,
          messageId,
          instanceId,
          version: before?.version ?? 0,
          data: currentData,
          ...(before?.type !== undefined ? { type: before.type } : {}),
          ...(before?.fallbackText !== undefined
            ? { fallbackText: before.fallbackText }
            : {}),
        });
      }
      throw error;
    });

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
