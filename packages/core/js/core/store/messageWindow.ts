/**
 * Internal message-window operations for {@link ChatomStore}: ordered insertion,
 * bounded eviction, `client_message_id` indexing, and placeholder reconciliation.
 */

import type { ChannelId, Message, MessageId } from "../types.js";
import type { NormalizedState, StoredMessage } from "../store.js";

export const EMPTY_MESSAGES: readonly StoredMessage[] = Object.freeze([]);

const tsCache = new WeakMap<StoredMessage, number>();

export function normCap(n: number | undefined): number | undefined {
  return n !== undefined && n >= 1 && Number.isFinite(n) ? Math.floor(n) : undefined;
}

export function orderedMessages(
  ids: MessageId[] | undefined,
  byId: Record<MessageId, StoredMessage> | undefined,
): readonly StoredMessage[] {
  if (!ids || !byId) return EMPTY_MESSAGES;
  const result: StoredMessage[] = [];
  for (const id of ids) {
    const message = byId[id];
    if (message) result.push(message);
  }
  return result;
}

export function toStored(message: Message): StoredMessage {
  return { ...message };
}

export function emptyStoredMessage(
  overrides: Partial<StoredMessage> & Pick<StoredMessage, "id" | "channel_id" | "sender">,
): StoredMessage {
  return {
    content: null,
    nodes: [],
    position: 0,
    revision: 1,
    viewer_state: null,
    type: "regular",
    status: "sent",
    body: null,
    silent: false,
    reply_to_id: null,
    parent_id: null,
    reaction_summary: null,
    client_message_id: null,
    extra_data: null,
    edited_at: null,
    created_at: null,
    updated_at: null,
    extra: null,
    ...overrides,
  };
}

function indexMessageClientId(
  index: Map<string, MessageId>,
  message: StoredMessage,
): void {
  if (message._local?.clientMessageId !== undefined) {
    index.set(message._local.clientMessageId, message.id);
  }
  if (message.client_message_id !== null) {
    index.set(message.client_message_id, message.id);
  }
}

export function rebuildClientIdIndex(
  index: Map<string, MessageId>,
  byId: Record<MessageId, StoredMessage>,
): void {
  index.clear();
  for (const message of Object.values(byId)) {
    indexMessageClientId(index, message);
  }
}

function unindexMessageClientId(
  index: Map<string, MessageId> | undefined,
  message: StoredMessage,
): void {
  if (index === undefined) return;
  const localId = message._local?.clientMessageId;
  if (localId !== undefined && index.get(localId) === message.id) {
    index.delete(localId);
  }
  const serverId = message.client_message_id;
  if (serverId !== null && index.get(serverId) === message.id) {
    index.delete(serverId);
  }
}

function findByClientMessageId(
  state: NormalizedState,
  channelId: ChannelId,
  clientMessageId: string,
  clientIdIndex: Map<string, MessageId>,
): MessageId | undefined {
  const byId = state.messages[channelId];
  if (!byId) {
    return undefined;
  }
  const indexedId = clientIdIndex.get(clientMessageId);
  if (indexedId !== undefined) {
    const candidate = byId[indexedId];
    if (
      candidate !== undefined &&
      (candidate._local?.clientMessageId === clientMessageId ||
        candidate.client_message_id === clientMessageId)
    ) {
      return candidate.id;
    }
    clientIdIndex.delete(clientMessageId);
  }
  return undefined;
}

export function clearPendingPlaceholder(
  s: NormalizedState,
  channelId: ChannelId,
  clientId: string | null | undefined,
  incomingId: MessageId,
  clientIdIndex: Map<string, MessageId>,
): NormalizedState {
  if (clientId === null || clientId === undefined) return s;
  const pendingId = findByClientMessageId(s, channelId, clientId, clientIdIndex);
  return pendingId !== undefined && pendingId !== incomingId
    ? removeMessageFrom(s, channelId, pendingId, clientIdIndex)
    : s;
}

/** Batch-insert messages into a channel with a single object/array copy. */
export function insertMessagesBatch(
  state: NormalizedState,
  channelId: ChannelId,
  messages: StoredMessage[],
  maxMessages: number | undefined,
  replace: boolean,
  clientIdIndex: Map<string, MessageId>,
): NormalizedState {
  const nextById: Record<MessageId, StoredMessage> = replace
    ? {}
    : { ...(state.messages[channelId] ?? {}) };
  let nextIds: MessageId[] | undefined = replace ? [] : undefined;
  let changed = replace;

  for (const message of messages) {
    const existing = nextById[message.id];
    if (existing && message.revision < existing.revision) {
      continue;
    }
    let merged: StoredMessage;
    if (existing) {
      unindexMessageClientId(clientIdIndex, existing);
      merged = { ...existing, ...message };
      if (message._local === undefined) Reflect.deleteProperty(merged, "_local");
    } else {
      merged = message;
      nextIds ??= replace ? [] : [...(state.messageIds[channelId] ?? [])];
      insertOrderedInPlace(nextIds, merged, nextById);
    }
    nextById[message.id] = merged;
    indexMessageClientId(clientIdIndex, merged);
    changed = true;
  }

  if (maxMessages !== undefined) {
    const currentIds = nextIds ?? state.messageIds[channelId];
    if (currentIds !== undefined && currentIds.length > maxMessages) {
      const candidateIds = nextIds ?? [...currentIds];
      if (trimWindowInPlace(nextById, candidateIds, maxMessages, clientIdIndex)) {
        nextIds = candidateIds;
        changed = true;
      }
    }
  }
  if (!changed) {
    return state;
  }
  return {
    ...state,
    messages: { ...state.messages, [channelId]: nextById },
    ...(nextIds !== undefined
      ? { messageIds: { ...state.messageIds, [channelId]: nextIds } }
      : {}),
  };
}

function cachedTs(message: StoredMessage): number {
  let ts = tsCache.get(message);
  if (ts !== undefined) return ts;
  const parsed = message.created_at ? Date.parse(message.created_at) : Number.NaN;
  // Pending (no created_at) → +Infinity so it sorts newest (front).
  ts = Number.isNaN(parsed) ? Number.POSITIVE_INFINITY : parsed;
  tsCache.set(message, ts);
  return ts;
}

/**
 * Insert a new id into a newest-first id list at the right position by
 * (`created_at`, id) in O(log N) comparisons. Pending messages sort to the front.
 */
function insertOrderedInPlace(
  result: MessageId[],
  message: StoredMessage,
  byId: Record<MessageId, StoredMessage>,
): void {
  const keyTs = cachedTs(message);
  const keyId = message.id;

  let lo = 0;
  let hi = result.length;
  while (lo < hi) {
    const mid = (lo + hi) >>> 1;
    const other = byId[required(result[mid])];
    if (!other) {
      hi = mid;
      continue;
    }
    const otherTs = cachedTs(other);
    const cmp =
      keyTs !== otherTs
        ? otherTs - keyTs
        : keyId < other.id
          ? 1
          : keyId > other.id
            ? -1
            : 0;
    if (cmp < 0) hi = mid;
    else lo = mid + 1;
  }
  result.splice(lo, 0, keyId);
}

/** Evict oldest settled messages beyond `maxMessages` while keeping pending/failed rows. */
export function trimWindowInPlace(
  byId: Record<MessageId, StoredMessage>,
  ids: MessageId[],
  maxMessages: number | undefined,
  clientIdIndex?: Map<string, MessageId>,
): boolean {
  if (maxMessages === undefined || ids.length <= maxMessages) return false;
  let trimmed = false;
  for (let i = ids.length - 1; i >= 0 && ids.length > maxMessages; i -= 1) {
    const id = required(ids[i]);
    const existing = byId[id];
    const st = existing?._local?.status;
    if (st === "pending" || st === "failed") continue;
    ids.splice(i, 1);
    if (existing !== undefined) {
      unindexMessageClientId(clientIdIndex, existing);
    }
    Reflect.deleteProperty(byId, id);
    trimmed = true;
  }
  return trimmed;
}

export function removeMessageFrom(
  state: NormalizedState,
  channelId: ChannelId,
  messageId: MessageId,
  clientIdIndex?: Map<string, MessageId>,
): NormalizedState {
  const byId = state.messages[channelId];
  const existing = byId?.[messageId];
  if (existing === undefined) {
    return state;
  }
  unindexMessageClientId(clientIdIndex, existing);
  return {
    ...state,
    messages: { ...state.messages, [channelId]: omit(byId, messageId) },
    messageIds: {
      ...state.messageIds,
      [channelId]: (state.messageIds[channelId] ?? []).filter(
        (id) => id !== messageId,
      ),
    },
  };
}

export function omit<T>(
  record: Record<string, T> | undefined,
  key: string,
): Record<string, T> {
  if (record?.[key] === undefined) {
    return record ?? {};
  }
  const rest = { ...record };
  Reflect.deleteProperty(rest, key);
  return rest;
}

/** Narrow an expected value and fail at the owning boundary if absent. */
export function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) {
    throw new Error("Expected a present value.");
  }
  return value;
}
