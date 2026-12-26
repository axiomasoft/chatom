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
  if (!index) return;
  const del = (key: string | null | undefined): void => {
    if (key != null && index.get(key) === message.id) index.delete(key);
  };
  del(message._local?.clientMessageId);
  del(message.client_message_id);
}

export function clearPendingPlaceholder(
  s: NormalizedState,
  channelId: ChannelId,
  clientId: string | null | undefined,
  incomingId: MessageId,
  clientIdIndex: Map<string, MessageId>,
): NormalizedState {
  if (clientId == null) return s;
  const indexedId = clientIdIndex.get(clientId);
  const candidate = indexedId !== undefined ? s.messages[channelId]?.[indexedId] : undefined;
  if (
    candidate === undefined ||
    (candidate._local?.clientMessageId !== clientId && candidate.client_message_id !== clientId)
  ) {
    if (indexedId !== undefined) clientIdIndex.delete(clientId);
    return s;
  }
  return candidate.id !== incomingId
    ? removeMessageFrom(s, channelId, candidate.id, clientIdIndex)
    : s;
}

/** Batch-insert messages into a channel with O(N + M) merge and a single state copy. */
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
  const addedIds: MessageId[] = [];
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
      addedIds.push(message.id);
    }
    nextById[message.id] = merged;
    indexMessageClientId(clientIdIndex, merged);
    changed = true;
  }

  let nextIds: MessageId[] | undefined = replace ? [] : undefined;
  if (addedIds.length > 0) {
    const cmp = (aId: MessageId, bId: MessageId): number => {
      const a = nextById[aId];
      const b = nextById[bId];
      if (!a || !b) return !a ? (b ? 1 : 0) : -1;
      return (cachedTs(b) - cachedTs(a)) || (aId < bId ? 1 : aId > bId ? -1 : 0);
    };
    addedIds.sort(cmp);
    const existingIds = replace ? undefined : state.messageIds[channelId];
    if (!existingIds?.length) {
      nextIds = addedIds;
    } else if (cmp(existingIds.at(-1) ?? "", addedIds[0] ?? "") <= 0) {
      nextIds = [...existingIds, ...addedIds];
    } else if (cmp(addedIds.at(-1) ?? "", existingIds[0] ?? "") <= 0) {
      nextIds = [...addedIds, ...existingIds];
    } else {
      nextIds = [];
      let i = 0;
      let j = 0;
      while (i < existingIds.length || j < addedIds.length) {
        const a = existingIds[i];
        const b = addedIds[j];
        if (a !== undefined && (b === undefined || cmp(a, b) <= 0)) {
          nextIds.push(a);
          i += 1;
        } else if (b !== undefined) {
          nextIds.push(b);
          j += 1;
        }
      }
    }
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
  if (ts === undefined) {
    ts = Date.parse(message.created_at ?? "");
    if (Number.isNaN(ts)) ts = Number.POSITIVE_INFINITY;
    tsCache.set(message, ts);
  }
  return ts;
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
