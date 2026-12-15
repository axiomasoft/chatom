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
 *   4a. On the `{ data }` response → reconcile the actor's projected state.
 *       A concurrent external update requires a receipt-only replay first.
 *   4b. Matching key and target broadcasts are skipped as possible echoes.
 *   4c. On error → roll back and rethrow when the committed base is known. If
 *       confirmation fails, keep the visible state and mark a recovery gap.
 */

import type { ChatomClient } from "./client.js";
import { clearExtensionActionEchoes, type ChatomStore } from "./store.js";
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
   * new aggregate `data` to show immediately. May be replayed when an earlier
   * queued action settles; a recovery gap can leave it visible until refreshed.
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
  visible: Record<string, unknown>;
  visibleVersion: number;
  updates: number;
  uncertain: boolean;
  pending: ExtensionActionOptions["optimistic"][];
  tail: Promise<void>;
}

const BLOOM_WORDS = 2048;
const BLOOM_ROTATE_AT = 4096;

interface RotatingBloom {
  current: Uint32Array;
  previous: Uint32Array | null;
  inserts: number;
}

interface EchoHistory {
  evictedEvents: RotatingBloom | null;
  evictedKeys: RotatingBloom | null;
  uncertainKeys: RotatingBloom | null;
}

interface ActionGeneration {
  queues: Map<string, ActionQueue>;
  cancellations: Set<() => void>;
  eventIds: Map<string, string | null>;
  pendingEvents: Map<string, { ids: Set<string>; characters: number; overflow: boolean }>;
  activeTokens: Map<string, number>;
  history: EchoHistory;
  closed: boolean;
}

const actionQueues = new WeakMap<ChatomStore, ActionGeneration>();
const echoHistories = new WeakMap<ChatomStore, EchoHistory>();

function actionEventKey(space: string, channelId: ChannelId, messageId: MessageId, instanceId: string, key: string): string {
  return JSON.stringify([space, channelId, messageId, instanceId, key]);
}

// A rotating bounded filter avoids saturation over long sessions while keeping
// zero false negatives inside the rolling window; a false positive triggers recovery.
function bloomBits(bits: Uint32Array, value: string, remember: boolean): boolean {
  let first = 2166136261;
  let second = 2654435769;
  for (let index = 0; index < value.length; index += 1) {
    const character = value.charCodeAt(index);
    first = Math.imul(first ^ character, 16777619);
    second = Math.imul(second ^ character, 2246822507);
  }
  let present = true;
  for (const hash of [first, second]) {
    const bit = (hash >>> 0) % (bits.length * 32);
    const word = bit >>> 5;
    const mask = 1 << (bit & 31);
    const previous = bits[word] ?? 0;
    if ((previous & mask) === 0) present = false;
    if (remember) bits[word] = previous | mask;
  }
  return present;
}

function createBloom(): RotatingBloom {
  return { current: new Uint32Array(BLOOM_WORDS), previous: null, inserts: 0 };
}

function rememberBloom(bloom: RotatingBloom, value: string): void {
  if (bloom.inserts >= BLOOM_ROTATE_AT) {
    bloom.previous = bloom.current;
    bloom.current = new Uint32Array(BLOOM_WORDS);
    bloom.inserts = 0;
  }
  if (!bloomBits(bloom.current, value, true)) {
    bloom.inserts += 1;
  }
}

function hasBloom(bloom: RotatingBloom | null | undefined, value: string): boolean {
  if (bloom == null) return false;
  return (
    bloomBits(bloom.current, value, false) ||
    (bloom.previous !== null && bloomBits(bloom.previous, value, false))
  );
}

function rememberEvictedEvent(history: EchoHistory, token: string, eventId: string | null | undefined): void {
  if (eventId == null) return;
  const parts = JSON.parse(token) as string[];
  parts[4] = eventId;
  rememberBloom(history.evictedKeys ??= createBloom(), token);
  rememberBloom(history.evictedEvents ??= createBloom(), JSON.stringify(parts));
}

/** @internal Decide whether a matching-key event is a confirmed echo. */
export function skipExtensionActionEvent(
  store: ChatomStore,
  space: string,
  target: { channelId: ChannelId; messageId: MessageId; instanceId: string },
  key: string,
  eventId: string,
): boolean {
  const current = actionQueues.get(store);
  const generation = current?.closed ? undefined : current;
  const history = echoHistories.get(store);
  const ids = generation?.eventIds;
  const token = actionEventKey(space, target.channelId, target.messageId, target.instanceId, key);
  const pending = generation?.pendingEvents.get(token);
  if (pending) {
    if (pending.ids.size >= 64 || eventId.length > 512 || pending.characters + eventId.length > 8192) {
      pending.overflow = true;
    } else if (!pending.ids.has(eventId)) {
      pending.ids.add(eventId);
      pending.characters += eventId.length;
    }
    return true;
  }
  const hasKnownAction = ids?.has(token) ?? false;
  if (hasKnownAction && ids?.get(token) === eventId) return true;
  if (hasBloom(history?.evictedKeys, token)
    && hasBloom(history?.evictedEvents, actionEventKey(space, target.channelId, target.messageId, target.instanceId, eventId))) {
    store.requireRecovery(target.channelId);
    return true;
  }
  if (hasBloom(history?.uncertainKeys, token)) {
    store.requireRecovery(target.channelId);
    return true;
  }
  if (hasKnownAction) return false;
  if (!store.isOwnExtensionAction(key, target)) return false;
  store.requireRecovery(target.channelId);
  return true;
}

/** @internal Discard queued work when the store's acting user changes. */
export function invalidateExtensionActions(store: ChatomStore): void {
  const generation = actionQueues.get(store);
  if (generation?.closed) return;
  if (generation) {
    generation.closed = true;
    for (const [token, eventId] of generation.eventIds) rememberEvictedEvent(generation.history, token, eventId);
    for (const token of generation.activeTokens.keys()) rememberBloom(generation.history.uncertainKeys ??= createBloom(), token);
  }
  generation?.cancellations.forEach((cancel) => { cancel(); });
  generation?.cancellations.clear();
  actionQueues.delete(store);
  clearExtensionActionEchoes(store);
}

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
  onRecoveryNeeded?: () => void,
  isActorCurrent?: () => boolean,
): ExtensionActionDispatch {
  const existing = actionQueues.get(store);
  const history = echoHistories.get(store) ?? { evictedEvents: null, evictedKeys: null, uncertainKeys: null };
  echoHistories.set(store, history);
  const generation: ActionGeneration = existing ?? { queues: new Map(), cancellations: new Set(), eventIds: new Map(), pendingEvents: new Map(), activeTokens: new Map(), history, closed: false };
  if (!existing) actionQueues.set(store, generation);
  const generate = options.generateId ?? defaultIdempotencyKey;
  const idempotencyKey = options.idempotencyKey ?? generate();
  const actorChanged = () => generation.closed || actionQueues.get(store) !== generation || (isActorCurrent !== undefined && !isActorCurrent());
  if (actorChanged()) return { idempotencyKey, result: Promise.reject(new Error("Action actor changed.")) };
  const { optimistic } = options;
  const input = { actionId: options.actionId, value: options.value, idempotencyKey };
  const space = options.space !== undefined ? { space: options.space } : {};
  const resolvedSpace = client.context.space(options.space) ?? "default";
  const eventToken = actionEventKey(resolvedSpace, channelId, messageId, instanceId, idempotencyKey);
  const echoTarget = { channelId, messageId, instanceId };
  const before = findExtension(store, channelId, messageId, instanceId);
  const currentData = before?.data ?? {};
  const optimisticData = optimistic?.(currentData);
  if (actorChanged()) return { idempotencyKey, result: Promise.reject(new Error("Action actor changed.")) };
  generation.activeTokens.set(eventToken, (generation.activeTokens.get(eventToken) ?? 0) + 1);
  const { queues } = generation;
  const requireRecovery = () => {
    store.requireRecovery(channelId);
    try { onRecoveryNeeded?.(); } catch { /* The gap remains available to the caller. */ }
  };
  const requireCurrentActor = () => {
    if (actorChanged()) throw new Error("Action actor changed.");
  };
  const key = `${channelId}\0${messageId}\0${instanceId}`;
  const queue = queues.get(key) ?? {
    data: currentData,
    version: before?.version ?? 0,
    visible: currentData,
    visibleVersion: before?.version ?? 0,
    updates: 0,
    uncertain: false,
    pending: [],
    tail: Promise.resolve(),
  };
  queues.set(key, queue);
  const observe = (extension: MessageExtension | undefined) => {
    if (extension && (extension.data !== queue.visible || extension.version !== queue.visibleVersion)) {
      queue.data = extension.data;
      queue.version = extension.version;
      queue.visible = extension.data;
      queue.visibleVersion = extension.version;
      queue.updates += 1;
    }
  };
  observe(before);
  queue.pending.push(optimistic);
  store.markOwnExtensionAction(idempotencyKey, echoTarget);

  const apply = (data: Record<string, unknown>, version: number) => {
    queue.visible = data;
    queue.visibleVersion = version;
    store.applyExtensionUpdated({
      channelId, messageId, instanceId, version, data,
      ...(before?.type !== undefined ? { type: before.type } : {}),
      ...(before?.fallbackText !== undefined ? { fallbackText: before.fallbackText } : {}),
    });
  };
  const settle = (data?: Record<string, unknown>, preserveVisible = false) => {
    queue.pending.shift();
    if (data !== undefined) {
      queue.data = data;
      queue.version = (findExtension(store, channelId, messageId, instanceId)?.version ?? queue.version) + 1;
    }
    try {
      if (!preserveVisible && (data !== undefined || optimistic !== undefined)) {
        // Keep later clicks visible, rebasing them on this commit or rollback.
        let projected = queue.data;
        let version = queue.version;
        for (const reducer of queue.pending) {
          if (reducer !== undefined) {
            projected = reducer(projected);
            requireCurrentActor();
            version += 1;
          }
        }
        apply(projected, version);
      }
    } finally {
      if (queue.pending.length === 0) queues.delete(key);
    }
    requireCurrentActor();
  };

  // HTTP requests for an instance must commit in click order. A request-generation
  // fence alone cannot distinguish a late old snapshot from a later server commit.
  let updatesAtStart = 0;
  let sentInput = input;
  let requestSent = false;
  const controller = new AbortController();
  const request = queue.tail.then(() => {
    requireCurrentActor();
    // A long queue may outlive the bounded completed-echo cache.
    store.markOwnExtensionAction(idempotencyKey, echoTarget);
    observe(findExtension(store, channelId, messageId, instanceId));
    updatesAtStart = queue.updates;
    // Snapshot the JSON value once so a later caller mutation cannot change the replay fingerprint.
    const snapshot = JSON.parse(JSON.stringify({ value: input.value })) as { value?: unknown };
    requireCurrentActor();
    sentInput = { ...input, value: snapshot.value };
    generation.pendingEvents.set(eventToken, { ids: new Set(), characters: 0, overflow: false });
    requestSent = true;
    return client.nodes.action(messageId, instanceId, sentInput, { ...space, signal: controller.signal });
  });
  const processed = request.then(async (response) => {
    requireCurrentActor();
    const pending = generation.pendingEvents.get(eventToken);
    generation.pendingEvents.delete(eventToken);
    const eventId = response.event_id;
    const hasEventId = eventId === null || (typeof eventId === "string" && eventId.length > 0 && eventId.length <= 512);
    if (!hasEventId) rememberBloom(generation.history.uncertainKeys ??= createBloom(), eventToken);
    if (hasEventId) {
      const previous = generation.eventIds.get(eventToken);
      if (previous !== eventId) rememberEvictedEvent(generation.history, eventToken, previous);
      generation.eventIds.delete(eventToken);
      generation.eventIds.set(eventToken, eventId);
      if (generation.eventIds.size > 256) {
        const oldest = generation.eventIds.keys().next().value;
        if (oldest !== undefined) {
          rememberEvictedEvent(generation.history, oldest, generation.eventIds.get(oldest));
          generation.eventIds.delete(oldest);
        }
      }
    }
    let data = Object.fromEntries(Object.entries(response.data ?? {}));
    observe(findExtension(store, channelId, messageId, instanceId));
    if (pending?.overflow || (pending?.ids.size && !hasEventId)) {
      requireRecovery();
      queue.uncertain = true;
      settle(undefined, true);
      return data;
    }
    if (pending && [...pending.ids].some((id) => id !== eventId)) queue.updates += 1;
    if (queue.updates !== updatesAtStart) {
      for (let attempt = 0; attempt < 3; attempt += 1) {
        const updatesAtRead = queue.updates;
        const current = findExtension(store, channelId, messageId, instanceId);
        if (current === undefined) {
          settle(undefined, true);
          return data;
        }
        let timer: ReturnType<typeof setTimeout> | undefined;
        try {
          const projection = await Promise.race([
            client.nodes.replay(messageId, instanceId, sentInput, { ...space, signal: controller.signal }),
            new Promise<never>((_resolve, reject) => {
              timer = setTimeout(() => { controller.abort(); reject(new Error("Action replay timed out.")); }, 5000);
            }),
          ]);
          requireCurrentActor();
          if (hasEventId && projection.event_id !== eventId) throw new Error("Action replay event mismatch.");
          const latest = findExtension(store, channelId, messageId, instanceId);
          if (latest === undefined) {
            settle(undefined, true);
            return data;
          }
          if (queue.updates !== updatesAtRead || current !== latest) continue;
          data = Object.fromEntries(Object.entries(projection.data ?? {}));
          queue.uncertain = false;
          settle(data);
          return data;
        } catch {
          requireCurrentActor();
          break;
        } finally {
          if (timer !== undefined) clearTimeout(timer);
        }
      }
      requireRecovery();
      queue.uncertain = true;
      settle(undefined, true);
      return data;
    }
    queue.uncertain = false;
    settle(data);
    return data;
  }, (error: unknown) => {
    requireCurrentActor();
    if (requestSent) {
      rememberBloom(generation.history.uncertainKeys ??= createBloom(), eventToken);
    }
    const pending = generation.pendingEvents.get(eventToken);
    generation.pendingEvents.delete(eventToken);
    if (pending?.overflow || pending?.ids.size) {
      queue.uncertain = true;
    }
    observe(findExtension(store, channelId, messageId, instanceId));
    if (queue.uncertain) requireRecovery();
    settle(undefined, queue.uncertain);
    throw error;
  });
  let cancelAction!: () => void;
  const canceled = new Promise<never>((_resolve, reject) => {
    cancelAction = () => { controller.abort(); reject(new Error("Action actor changed.")); };
    generation.cancellations.add(cancelAction);
  });
  const result = Promise.race([processed, canceled]).finally(() => {
    generation.cancellations.delete(cancelAction);
    const remaining = (generation.activeTokens.get(eventToken) ?? 1) - 1;
    if (remaining === 0) generation.activeTokens.delete(eventToken);
    else generation.activeTokens.set(eventToken, remaining);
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
