/**
 * The normalized, framework-agnostic store.
 *
 * One immutable {@link NormalizedState} value lives behind a {@link Signal}.
 * Every mutation produces a new top-level object (so identity comparison wakes
 * subscribers) while structurally sharing the parts that did not change. All
 * mutations are *idempotent* and keyed by id, so a realtime event that also
 * arrives via a REST response — or arrives twice — converges to the same state.
 *
 * Ordering: messages within a channel are kept newest-first to mirror the core's
 * cursor history (`GET channels/{id}/messages`, newest-first). Optimistic
 * (pending) messages are appended to the front so they show immediately.
 */

import type { UnknownChatomEvent } from "../generated/events.js";
import type {
  ActorRef,
  WireFields,
  Channel,
  ChannelId,
  ChannelMember,
  Message,
  MessageDocument,
  MessageExtension,
  MessageId,
  RecoverySnapshot,
  UserId,
} from "./types.js";
import {
  createSignal,
  derive,
  type ReadableSignal,
  type Signal,
  type Unsubscribe,
} from "./signal.js";

/**
 * Asks the owner of the REST client to fetch one message (`GET /messages/{id}`) because a
 * realtime event carried it only partially. `revision` is the revision the event announced.
 */
export type MessageHydrationRequest = (
  channelId: ChannelId,
  messageId: MessageId,
  revision: number | undefined,
) => void;

/** How an authoritative single-message read met the stored row. */
export type HydrationOutcome = "applied" | "stale" | "deleted";

/** Lifecycle of an outgoing message from the local client's point of view. */
export type OutgoingStatus = "pending" | "sent" | "failed";

/**
 * A message as the store holds it: the wire {@link Message} fields plus a local
 * `_local` envelope describing optimistic state. `_local` is absent for messages
 * that originated on the server.
 */
export interface StoredMessage extends Omit<
  WireFields<Message>,
  "created_at" | "updated_at"
> {
  /** Context received from the creation event; never inferred or sent. */
  chatomorigin?: UnknownChatomEvent["chatomorigin"];
  chatomactor?: string;
  created_at: string | null;
  updated_at: string | null;
  /** Optimistic/local bookkeeping. Absent once the row is purely server-truth. */
  _local?: {
    /** Local lifecycle: pending → sent (reconciled) | failed (retryable). */
    status: OutgoingStatus;
    /** The `client_message_id` used to dedup against the broadcast/201. */
    clientMessageId: string;
    /** Exact JSON input and query space of a retryable send, absent on older local rows. */
    request?: { body: string; space?: string };
  };
}

/** Per-channel cursor/pagination bookkeeping for history (`loadMore`). */
export interface ChannelCursor {
  /** Server cursor for the next older page, or `null` at the end. */
  nextCursor: string | null;
  /** Whether more history is known to exist. */
  hasMore: boolean;
  /** True once at least one history page has been loaded. */
  loaded: boolean;
}

/** The whole normalized client state. Immutable — replaced on every mutation. */
export interface NormalizedState {
  /** Channels by id. */
  unknownEvents?: { kind: "unknown"; count: number; lastEnvelope: UnknownChatomEvent };
  channels: Record<ChannelId, Channel>;
  /** Order of the channel list (most-recent-activity first, consumer-driven). */
  channelIds: ChannelId[];
  /** Messages by id, channel-scoped. */
  messages: Record<ChannelId, Record<MessageId, StoredMessage>>;
  /** Ordered message ids per channel, newest-first. */
  messageIds: Record<ChannelId, MessageId[]>;
  /** Members by channel then actor identifier. */
  members: Record<ChannelId, Record<UserId, ChannelMember>>;
  /** Exact per-actor unread values from read responses and viewer.read, separate from the roster. */
  unreadCounts?: Record<ChannelId, Record<string, number>>;
  /** Ephemeral typing user ids per channel. */
  typing: Record<ChannelId, UserId[]>;
  /** Ephemeral presence (online) user ids per channel. */
  presence: Record<ChannelId, UserId[]>;
  /** History cursor state per channel. */
  cursors: Record<ChannelId, ChannelCursor>;
  /** Authoritative pin and viewer state from the last recovery snapshot. */
  pins?: Record<ChannelId, MessageId[]>;
  viewerReadPositions?: Record<ChannelId, number | null>;
}

function emptyState(): NormalizedState {
  return {
    channels: {},
    channelIds: [],
    messages: {},
    messageIds: {},
    members: {},
    typing: {},
    presence: {},
    cursors: {},
    pins: {},
    viewerReadPositions: {},
    unreadCounts: {},
  };
}

const EMPTY_MESSAGES: readonly StoredMessage[] = Object.freeze([]);
const EMPTY_IDS: readonly UserId[] = Object.freeze([]);
const DEFAULT_CURSOR: ChannelCursor = Object.freeze({
  nextCursor: null,
  hasMore: false,
  loaded: false,
});

/** Configuration for {@link ChatomStore}. */
export interface ChatomStoreOptions {
  /** Optional cap on retained settled messages per channel (evicts oldest non-pending rows). */
  maxMessagesPerChannel?: number | undefined;
}

/** Max remembered own-action idempotency keys before the oldest is evicted. */
const OWN_ECHO_CAP = 256;
/** Max remembered event ids for realtime deduplication. */
const MAX_SEEN_EVENTS = 500;
/** Max remembered message deletion tombstones before the oldest is evicted. */
const MAX_TOMBSTONES = 2000;

interface ExtensionEchoTarget {
  channelId: ChannelId;
  messageId: MessageId;
  instanceId: string;
}

/**
 * The normalized store: a signal of {@link NormalizedState} plus typed,
 * idempotent mutators and granular selectors. Realtime, optimistic and REST
 * layers all funnel their changes through these mutators, so dedup/reconcile
 * logic lives in exactly one place.
 */
let resetOwnActionEchoes: (store: ChatomStore) => void;

export class ChatomStore {
  private readonly signal: Signal<NormalizedState>;

  /** Bounded keys used to skip locally initiated extension echoes. */
  private readonly ownActionEchoes = new Set<string>();
  private readonly unknownEventHandlers = new Set<(event: UnknownChatomEvent) => void>();
  private readonly seenEventIds = new Set<string>();
  private readonly deletedMessages = new Set<string>();
  private readonly lastChannelPosition = new Map<string, number>();
  private readonly recoveryByChannel = new Map<string, "current" | "gap">();
  private messageHydration: MessageHydrationRequest | null = null;
  private readonly presenceSnapshots = new Map<ChannelId, Set<Map<UserId, boolean>>>();
  private readonly clientIdIndex = new Map<ChannelId, Map<string, MessageId>>();
  private readonly maxMessagesPerChannel: number | undefined;

  constructor(initial: NormalizedState = emptyState(), options: ChatomStoreOptions = {}) {
    this.signal = createSignal(initial);
    this.maxMessagesPerChannel = normCap(options.maxMessagesPerChannel);
    for (const [channelId, byId] of Object.entries(initial.messages)) {
      this.rebuildClientIdIndex(channelId, byId);
    }
  }

  // -- read -----------------------------------------------------------------

  /** The underlying signal (for adapters that want the whole state). */
  get state(): ReadableSignal<NormalizedState> {
    return this.signal;
  }

  /** Current snapshot. */
  snapshot(): NormalizedState {
    return this.signal.get();
  }

  /** The ordered channel list. */
  channels(): Channel[] {
    const s = this.signal.get();
    return s.channelIds
      .map((id) => s.channels[id])
      .filter((c): c is Channel => c !== undefined);
  }

  /** A single channel, or `undefined`. */
  channel(channelId: ChannelId): Channel | undefined {
    return this.signal.get().channels[channelId];
  }

  /** Ordered messages for a channel (newest-first), as stored. */
  messages(channelId: ChannelId): readonly StoredMessage[] {
    const s = this.signal.get();
    return orderedMessages(s.messageIds[channelId], s.messages[channelId]);
  }

  /** Members of a channel. */
  members(channelId: ChannelId): ChannelMember[] {
    const byUser = this.signal.get().members[channelId];
    return byUser ? Object.values(byUser) : [];
  }

  /** Typing user ids for a channel. */
  typing(channelId: ChannelId): readonly UserId[] {
    return this.signal.get().typing[channelId] ?? EMPTY_IDS;
  }

  /** Online user ids for a channel. */
  presence(channelId: ChannelId): readonly UserId[] {
    return this.signal.get().presence[channelId] ?? EMPTY_IDS;
  }

  /** Cursor/pagination state for a channel. */
  cursor(channelId: ChannelId): ChannelCursor {
    return this.signal.get().cursors[channelId] ?? DEFAULT_CURSOR;
  }

  // -- selectors (granular signals) -----------------------------------------

  /** A derived signal of the ordered channel list. */
  selectChannels(): ReadableSignal<Channel[]> {
    let ids: ChannelId[] | undefined;
    let byId: Record<ChannelId, Channel> | undefined;
    let result: Channel[] = [];
    return derive(
      this.signal,
      (s) => {
        if (ids !== s.channelIds || byId !== s.channels) {
          ids = s.channelIds;
          byId = s.channels;
          result = ids
            .map((id) => byId?.[id])
            .filter((c): c is Channel => c !== undefined);
        }
        return result;
      },
      shallowArrayEquals,
    );
  }

  /** A derived signal of a channel's messages (newest-first). */
  selectMessages(
    channelId: ChannelId,
  ): ReadableSignal<readonly StoredMessage[]> {
    let ids: MessageId[] | undefined;
    let byId: Record<MessageId, StoredMessage> | undefined;
    let result = EMPTY_MESSAGES;
    return derive(
      this.signal,
      (s) => {
        // Both slices are immutable. Typing, cursor and other channel updates
        // can reuse this projection without walking the history.
        if (ids !== s.messageIds[channelId] || byId !== s.messages[channelId]) {
          ids = s.messageIds[channelId];
          byId = s.messages[channelId];
          result = orderedMessages(ids, byId);
        }
        return result;
      },
      shallowArrayEquals,
    );
  }

  /** A derived signal of a channel's typing user ids. */
  selectTyping(channelId: ChannelId): ReadableSignal<readonly UserId[]> {
    return derive(
      this.signal,
      (s) => s.typing[channelId] ?? EMPTY_IDS,
      shallowArrayEquals,
    );
  }

  /** A derived signal of a channel's online user ids. */
  selectPresence(channelId: ChannelId): ReadableSignal<readonly UserId[]> {
    return derive(
      this.signal,
      (s) => s.presence[channelId] ?? EMPTY_IDS,
      shallowArrayEquals,
    );
  }

  /** A derived signal of a channel's cursor state. */
  selectCursor(channelId: ChannelId): ReadableSignal<ChannelCursor> {
    return derive(this.signal, (s) => s.cursors[channelId] ?? DEFAULT_CURSOR);
  }

  // -- channel mutations -----------------------------------------------------

  /** Insert/replace channels, preserving (and extending) list order. */
  upsertChannels(channels: Channel[]): void {
    if (channels.length === 0) {
      return;
    }
    this.signal.update((s) => {
      const byId = { ...s.channels };
      const order = [...s.channelIds];
      for (const channel of channels) {
        if (byId[channel.id] === undefined) {
          order.push(channel.id);
        }
        byId[channel.id] = channel;
      }
      return { ...s, channels: byId, channelIds: order };
    });
  }

  /** Insert/replace a single channel. */
  upsertChannel(channel: Channel): void {
    this.upsertChannels([channel]);
  }

  /** Remove a channel and all of its scoped state. */
  removeChannel(channelId: ChannelId): void {
    this.presenceSnapshots.get(channelId)?.clear();
    this.presenceSnapshots.delete(channelId);
    this.lastChannelPosition.delete(channelId);
    this.recoveryByChannel.delete(channelId);
    this.clientIdIndex.delete(channelId);
    const prefix = `${channelId}\0`;
    for (const key of this.deletedMessages) {
      if (key.startsWith(prefix)) {
        this.deletedMessages.delete(key);
      }
    }
    this.signal.update((s) => {
      const channels = omit(s.channels, channelId);
      return {
        ...s,
        channels,
        channelIds: s.channelIds.filter((id) => id !== channelId),
        messages: omit(s.messages, channelId),
        messageIds: omit(s.messageIds, channelId),
        members: omit(s.members, channelId),
        typing: omit(s.typing, channelId),
        presence: omit(s.presence, channelId),
        unreadCounts: omit(s.unreadCounts, channelId),
        cursors: omit(s.cursors, channelId),
        pins: omit(s.pins, channelId),
        viewerReadPositions: omit(s.viewerReadPositions, channelId),
      };
    });
  }

  // -- message mutations -----------------------------------------------------

  /**
   * Insert or merge a server message. Idempotent: a second insert of the same id
   * merges fields (server truth wins) and never duplicates the id. Newest-first
   * ordering by `created_at` then id; ties keep existing position.
   */
  upsertMessage(message: Message): void {
    if (this.deletedMessages.has(this.messageKey(message.channel_id, message.id))) return;
    this.insertBatch(message.channel_id, [toStored(message)], false);
  }

  /** Insert/merge a page of server messages (history load) in a single batched state transition. */
  upsertMessages(channelId: ChannelId, messages: Message[]): void {
    if (messages.length === 0) return;
    const items: StoredMessage[] = [];
    for (const message of messages) {
      if (!this.deletedMessages.has(this.messageKey(channelId, message.id))) items.push(toStored(message));
    }
    if (items.length > 0) this.insertBatch(channelId, items, false, false);
  }

  /**
   * Insert a fully local optimistic message (status `pending`). The
   * `client_message_id` is stored on `_local.clientMessageId` for later
   * reconcile/dedup.
   */
  insertOptimistic(message: StoredMessage): void {
    this.insertBatch(message.channel_id, [message], false);
  }

  private insertBatch(channelId: ChannelId, items: StoredMessage[], replace: boolean, trim = true): void {
    const index = this.channelClientIdIndex(channelId);
    this.signal.update((s) => {
      if (replace) {
        index.clear();
      }
      return insertMessagesBatch(s, channelId, items, trim ? this.maxMessagesPerChannel : undefined, replace, index);
    });
  }

  /**
   * Reconcile an optimistic message with its server twin. Finds the pending row
   * by `client_message_id` (the local `_local.clientMessageId` or the server
   * field), removes the placeholder if its id differs, and inserts the server
   * message as settled truth. Idempotent — a duplicate broadcast after the 201
   * is absorbed.
   */
  reconcileMessage(channelId: ChannelId, server: Message): void {
    const index = this.channelClientIdIndex(channelId);
    this.signal.update((s) => {
      const next = clearPendingPlaceholder(s, channelId, server.client_message_id, server.id, index);
      if (this.deletedMessages.has(this.messageKey(channelId, server.id))) return next;
      return insertMessagesBatch(next, channelId, [toStored(server)], this.maxMessagesPerChannel, false, index);
    });
  }

  /**
   * Apply a thin realtime notice. Present wire fields overlay an existing row.
   * Absent fields keep the HTTP values. A tombstoned id is not resurrected.
   */
  mergeMessageNotice(
    channelId: ChannelId,
    notice: Partial<Message> & Pick<StoredMessage, "chatomorigin" | "chatomactor"> &
      Pick<Message, "id" | "channel_id" | "sender" | "type">,
  ): void {
    if (this.deletedMessages.has(this.messageKey(channelId, notice.id))) {
      return;
    }
    const index = this.channelClientIdIndex(channelId);
    this.signal.update((s) => {
      const next = clearPendingPlaceholder(s, channelId, notice.client_message_id, notice.id, index);
      const existing = next.messages[channelId]?.[notice.id];
      if (
        existing?.revision !== undefined &&
        notice.revision !== undefined &&
        notice.revision <= existing.revision
      ) {
        return next;
      }
      const merged: StoredMessage = existing
        ? { ...existing }
        : {
            content: null,
            nodes: [],
            position: 0,
            revision: 1,
            viewer_state: null,
            id: notice.id,
            channel_id: notice.channel_id,
            sender: notice.sender,
            type: notice.type,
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
          };
      merged.type = notice.type;
      merged.sender = notice.sender;
      if (notice.chatomorigin !== undefined) merged.chatomorigin = notice.chatomorigin;
      if (notice.chatomactor !== undefined) merged.chatomactor = notice.chatomactor;
      if (notice.body !== undefined) merged.body = notice.body;
      if (notice.content !== undefined) merged.content = notice.content;
      if (notice.position !== undefined) merged.position = notice.position;
      if (notice.client_message_id !== undefined) merged.client_message_id = notice.client_message_id;
      if (notice.revision !== undefined && (!existing || notice.revision >= existing.revision)) {
        merged.revision = notice.revision;
      }
      return insertMessagesBatch(next, channelId, [merged], this.maxMessagesPerChannel, false, index);
    });
  }

  /** Observe forward-compatible events. Only the latest envelope is retained. */
  onUnknownEvent(handler: (event: UnknownChatomEvent) => void): () => void {
    this.unknownEventHandlers.add(handler);
    return () => { this.unknownEventHandlers.delete(handler); };
  }

  recordUnknownEvent(envelope: UnknownChatomEvent): void {
    if (!this.acceptEvent(JSON.stringify([envelope.source, envelope.id]))) return;
    this.signal.update((state) => ({
      ...state,
      unknownEvents: {
        kind: "unknown",
        count: (state.unknownEvents?.count ?? 0) + 1,
        lastEnvelope: envelope,
      },
    }));
    for (const handler of this.unknownEventHandlers) {
      try { handler(envelope); } catch { /* Consumer hooks cannot break realtime. */ }
    }
  }

  /** True when this event id was not seen before. */
  acceptEvent(eventId: string): boolean {
    if (this.seenEventIds.has(eventId)) {
      return false;
    }
    addBounded(this.seenEventIds, eventId, MAX_SEEN_EVENTS);
    return true;
  }

  /**
   * A jump in channel position is a gap. The snapshot path must replace state.
   */
  noteChannelPosition(
    channelId: ChannelId,
    position: number,
  ): "current" | "gap" {
    const last = this.lastChannelPosition.get(channelId);
    if (last !== undefined && position > last + 1) {
      this.recoveryByChannel.set(channelId, "gap");
    }
    if (last === undefined || position > last) {
      this.lastChannelPosition.set(channelId, position);
    }
    return this.recovery(channelId);
  }

  recovery(channelId: ChannelId): "current" | "gap" {
    return this.recoveryByChannel.get(channelId) ?? "current";
  }

  /** Request another authoritative read for an unordered durable notice. */
  requireRecovery(channelId: ChannelId): void {
    this.recoveryByChannel.set(channelId, "gap");
  }

  /** Authoritative snapshot replacement clears a gap for that channel. */
  replaceChannelMessages(channelId: ChannelId, messages: Message[]): void {
    this.recoveryByChannel.set(channelId, "current");
    this.lastChannelPosition.delete(channelId);
    for (const message of messages) {
      this.deletedMessages.delete(this.messageKey(channelId, message.id));
    }
    this.insertBatch(channelId, messages.map(toStored), true);
  }

  /** Evict oldest settled messages beyond `maxMessages` (preserving pending/failed local rows). */
  trimChannelMessages(channelId: ChannelId, maxMessages: number): void {
    const cap = normCap(maxMessages);
    if (cap !== undefined) {
      const index = this.channelClientIdIndex(channelId);
      this.signal.update((s) => insertMessagesBatch(s, channelId, [], cap, false, index));
    }
  }

  /** Replace the complete bounded channel projection after an authorized snapshot. */
  replaceRecoverySnapshot(
    channelId: ChannelId,
    snapshot: RecoverySnapshot,
  ): void {
    if (snapshot.disposition === "clear" || snapshot.channel === null) {
      this.removeChannel(channelId);
      this.lastChannelPosition.delete(channelId);
      this.recoveryByChannel.set(channelId, "current");
      return;
    }
    if (snapshot.channel.id !== channelId) {
      throw new Error("Recovery snapshot channel mismatch.");
    }
    const existingChannel = this.signal.get().channels[channelId];
    const snapshotTitle =
      typeof snapshot.channel.title === "string" || snapshot.channel.title === null
        ? snapshot.channel.title
        : undefined;
    const snapshotLockedAt =
      typeof snapshot.channel.locked_at === "string" || snapshot.channel.locked_at === null
        ? snapshot.channel.locked_at
        : undefined;
    const channel: Channel = {
      ...snapshot.channel,
      title: snapshotTitle !== undefined ? snapshotTitle : (existingChannel?.title ?? null),
      locked_at: snapshotLockedAt !== undefined ? snapshotLockedAt : (existingChannel?.locked_at ?? null),
      created_at: snapshot.channel.created_at ?? existingChannel?.created_at ?? "",
      updated_at: snapshot.channel.updated_at ?? existingChannel?.updated_at ?? "",
    };
    const reactionCounts = new Map<string, Record<string, number>>();
    for (const reaction of snapshot.reactions) {
      const counts = reactionCounts.get(reaction.message_id) ?? {};
      counts[reaction.emoji] = (counts[reaction.emoji] ?? 0) + 1;
      reactionCounts.set(reaction.message_id, counts);
    }
    const previousMessages = this.signal.get().messages[channelId] ?? {};
    const byId: Record<MessageId, StoredMessage> = {};
    const ids: MessageId[] = [];
    for (const row of snapshot.messages) {
      // A tombstone (deleted, pending, hidden) carries no sender, type or silence: it is only a place in the stream.
      if (!row.visible || row.deleted || row.sender === null || row.type === null || row.silent === null) {
        addBounded(this.deletedMessages, this.messageKey(channelId, row.id), MAX_TOMBSTONES);
        continue;
      }
      this.deletedMessages.delete(this.messageKey(channelId, row.id));
      const previous = previousMessages[row.id];
      const sameSender = previous !== undefined && actorKey(previous.sender) === actorKey(row.sender);
      byId[row.id] = {
        nodes: row.nodes ?? [],
        position: row.position,
        viewer_state: row.viewer_state ?? null,
        ...(row.attachments !== undefined ? { attachments: row.attachments } : {}),

        id: row.id,
        channel_id: channelId,
        sender: row.sender,
        ...(row.sender_kind !== undefined ? { sender_kind: row.sender_kind } : {}),
        ...(sameSender && previous.chatomorigin !== undefined ? { chatomorigin: previous.chatomorigin } : {}),
        ...(sameSender && previous.chatomactor !== undefined ? { chatomactor: previous.chatomactor } : {}),
        type: row.type,
        status:
          row.status === "pending" || row.status === "hidden"
            ? "sent"
            : row.status,
        revision: row.revision,
        body: row.body,
        content: row.content,
        silent: row.silent,
        reply_to_id: row.reply_to_id,
        parent_id: row.parent_id,
        reaction_summary: row.reaction_summary !== undefined ? row.reaction_summary : reactionCounts.get(row.id) ?? null,
        client_message_id: row.client_message_id,
        extra_data: row.extra_data,
        edited_at: row.edited_at,
        created_at: row.created_at,
        updated_at: row.updated_at,
        extra: null,
      };
      ids.push(row.id);
    }
    const settledClientIds = new Set(Object.values(byId).map((message) => message.client_message_id).filter((id): id is string => id !== null));
    const pendingIds: MessageId[] = [];
    for (const [id, message] of Object.entries(previousMessages)) {
      if (byId[id] !== undefined) {
        continue;
      }
      if (message._local?.status === "pending" || message._local?.status === "failed") {
        if (settledClientIds.has(message._local.clientMessageId)) continue;
        byId[id] = message;
        pendingIds.push(id);
      }
    }
    const members: Record<UserId, ChannelMember> = {};
    for (const member of snapshot.members) {
      members[actorKey(member.member)] = member;
    }
    pendingIds.push(...ids);
    trimWindowInPlace(byId, pendingIds, this.maxMessagesPerChannel);
    this.rebuildClientIdIndex(channelId, byId);
    this.signal.update((state) => ({
      ...state,
      channels: { ...state.channels, [channelId]: channel },
      channelIds: state.channelIds.includes(channelId)
        ? state.channelIds
        : [...state.channelIds, channelId],
      messages: { ...state.messages, [channelId]: byId },
      messageIds: { ...state.messageIds, [channelId]: pendingIds },
      members: { ...state.members, [channelId]: members },
      pins: {
        ...state.pins,
        [channelId]: snapshot.pins.map((pin) => pin.message_id),
      },
      viewerReadPositions: {
        ...state.viewerReadPositions,
        [channelId]: snapshot.viewer.last_read_position,
      },
      cursors: {
        ...state.cursors,
        [channelId]: {
          nextCursor: snapshot.history_cursor,
          hasMore: snapshot.history_cursor !== null,
          loaded: true,
        },
      },
    }));
    this.lastChannelPosition.set(channelId, snapshot.high_position);
    this.recoveryByChannel.set(channelId, "current");
  }

  /** Mark an optimistic message as failed (retryable) by its local id. */
  markMessageFailed(channelId: ChannelId, messageId: MessageId): void {
    this.patchMessage(channelId, messageId, (existing) =>
      existing._local === undefined
        ? undefined
        : { ...existing, _local: { ...existing._local, status: "failed" } },
    );
  }

  private patchMessage(
    channelId: ChannelId,
    messageId: MessageId,
    transform: (existing: StoredMessage) => StoredMessage | undefined,
  ): void {
    this.signal.update((s) => {
      const byId = s.messages[channelId];
      const existing = byId?.[messageId];
      if (!existing) return s;
      const updated = transform(existing);
      if (!updated) return s;
      return {
        ...s,
        messages: { ...s.messages, [channelId]: { ...byId, [messageId]: updated } },
      };
    });
  }

  /**
   * Apply a `message.updated` broadcast: patch body/type/edited_at on an existing
   * message. A no-op if the message is unknown (history not yet loaded).
   */
  applyMessageEdited(patch: {
    id: MessageId;
    channel_id: ChannelId;
    type: Message["type"];
    body?: string | null;
    content?: MessageDocument;
    edited_at?: string | null;
    revision?: number;
  }): void {
    if (this.deletedMessages.has(this.messageKey(patch.channel_id, patch.id))) {
      return;
    }
    this.noteRevisionGap(patch.channel_id, patch.id, patch.revision);
    this.patchMessage(patch.channel_id, patch.id, (existing) =>
      patch.revision !== undefined && patch.revision <= existing.revision
        ? undefined
        : {
          ...existing,
          type: patch.type,
          ...(patch.body !== undefined ? { body: patch.body } : {}),
          ...(patch.content !== undefined ? { content: patch.content } : {}),
          ...(patch.edited_at !== undefined ? { edited_at: patch.edited_at } : {}),
          ...(patch.revision !== undefined ? { revision: patch.revision } : {}),
        },
    );
  }

  /** Remove a message by id from a channel (idempotent). */
  removeMessage(
    channelId: ChannelId,
    messageId: MessageId,
    revision?: number,
  ): void {
    const previousRevision = this.noteRevisionGap(channelId, messageId, revision);
    if (previousRevision !== undefined && revision !== undefined && revision <= previousRevision) return;
    addBounded(this.deletedMessages, this.messageKey(channelId, messageId), MAX_TOMBSTONES);
    this.signal.update((s) => removeMessageFrom(s, channelId, messageId, this.clientIdIndex.get(channelId)));
  }

  private channelClientIdIndex(channelId: ChannelId): Map<string, MessageId> {
    let index = this.clientIdIndex.get(channelId);
    if (index === undefined) {
      index = new Map<string, MessageId>();
      this.clientIdIndex.set(channelId, index);
    }
    return index;
  }

  private rebuildClientIdIndex(channelId: ChannelId, byId: Record<MessageId, StoredMessage>): void {
    const index = this.channelClientIdIndex(channelId);
    index.clear();
    for (const message of Object.values(byId)) {
      indexMessageClientId(index, message);
    }
  }

  private noteRevisionGap(
    channelId: ChannelId,
    messageId: MessageId,
    revision: number | undefined,
  ): number | undefined {
    const previous = this.signal.get().messages[channelId]?.[messageId]?.revision;
    if (previous !== undefined && revision !== undefined && revision > previous + 1) {
      this.recoveryByChannel.set(channelId, "gap");
    }
    return previous;
  }

  /** Register (or clear) the single consumer that hydrates partially delivered messages. */
  setMessageHydration(request: MessageHydrationRequest | null): void {
    this.messageHydration = request;
  }

  /** Ask the registered consumer for the full message; a no-op without one or for a tombstoned id. */
  requestMessageHydration(channelId: ChannelId, messageId: MessageId, revision?: number): void {
    if (this.deletedMessages.has(this.messageKey(channelId, messageId))) return;
    this.messageHydration?.(channelId, messageId, revision);
  }

  /** Whether the stored row already holds a canonical document. */
  hasMessageContent(channelId: ChannelId, messageId: MessageId): boolean {
    return (this.signal.get().messages[channelId]?.[messageId]?.content ?? null) !== null;
  }

  /**
   * Apply an authoritative `GET /messages/{id}` read. A tombstoned id is not resurrected and a
   * response older than the stored revision is discarded; an equal revision completes a partial row.
   */
  applyHydratedMessage(channelId: ChannelId, message: Message): HydrationOutcome {
    if (this.deletedMessages.has(this.messageKey(channelId, message.id))) return "deleted";
    const existing = this.signal.get().messages[channelId]?.[message.id];
    if (existing !== undefined && message.revision < existing.revision) return "stale";
    this.insertBatch(channelId, [toStored(message)], false);
    return "applied";
  }

  private messageKey(channelId: ChannelId, messageId: MessageId): string {
    return `${channelId}\0${messageId}`;
  }

  /** Set/replace a channel's cursor state (after a history load). */
  setCursor(channelId: ChannelId, cursor: ChannelCursor): void {
    this.signal.update((s) => ({
      ...s,
      cursors: { ...s.cursors, [channelId]: cursor },
    }));
  }

  // -- reactions -------------------------------------------------------------

  /**
   * Apply a `reaction.added` broadcast by bumping the emoji count on the
   * message's `reaction_summary`. No-op if the message is unknown.
   */
  applyReactionAdded(
    channelId: ChannelId,
    messageId: MessageId,
    emoji: string,
  ): void {
    this.adjustReaction(channelId, messageId, emoji, 1);
  }

  /**
   * Apply a `reaction.removed` broadcast by decrementing the emoji count (and
   * dropping the key at zero). No-op if the message is unknown.
   */
  applyReactionRemoved(
    channelId: ChannelId,
    messageId: MessageId,
    emoji: string,
  ): void {
    this.adjustReaction(channelId, messageId, emoji, -1);
  }

  private adjustReaction(
    channelId: ChannelId,
    messageId: MessageId,
    emoji: string,
    delta: number,
  ): void {
    this.patchMessage(channelId, messageId, (existing) => {
      const summary = { ...(existing.reaction_summary ?? {}) };
      const nextCount = (summary[emoji] ?? 0) + delta;
      if (nextCount > 0) {
        summary[emoji] = nextCount;
      } else {
        Reflect.deleteProperty(summary, emoji);
      }
      return {
        ...existing,
        reaction_summary: Object.keys(summary).length > 0 ? summary : null,
      };
    });
  }

  // -- nodes ------------------------------------------------------------

  /**
   * Replace an extension's data and version from a broadcast or action response.
   * Broadcast data is shared; action data is the actor's projection. Creates a
   * missing extension, ignores an unknown message, and shares unchanged state.
   */
  applyExtensionUpdated(patch: {
    channelId: ChannelId;
    messageId: MessageId;
    instanceId: string;
    version?: number;
    data: Record<string, unknown>;
    /** The extension slug, used only when CREATING a missing entry. */
    type?: string;
    /** Plaintext fallback, used only when CREATING a missing entry. */
    fallbackText?: string | null;
  }): void {
    this.patchMessage(patch.channelId, patch.messageId, (existing) => {
      const current = existing.nodes;
      const index = current.findIndex(
        (entry) => entry.instanceId === patch.instanceId,
      );

      let nextExtensions: MessageExtension[];
      if (index === -1) {
        const created: MessageExtension = {
          status: "ok",
          reason: null,

          type: patch.type ?? "",
          version: patch.version ?? 0,
          instanceId: patch.instanceId,
          fallbackText: patch.fallbackText ?? null,
          data: patch.data,
        };
        nextExtensions = [...current, created];
      } else {
        const prev = required(current[index]);
        const updated: MessageExtension = {
          ...prev,
          version: patch.version ?? prev.version,
          data: patch.data,
        };
        nextExtensions = [...current];
        nextExtensions[index] = updated;
      }

      return { ...existing, nodes: nextExtensions };
    });
  }

  /** Record a key for echo deduplication, evicting the oldest at the limit. */
  markOwnExtensionAction(idempotencyKey: string, target?: ExtensionEchoTarget): void {
    addBounded(this.ownActionEchoes, echoKey(idempotencyKey, target), OWN_ECHO_CAP);
  }

  /** Check whether an extension echo carries a locally initiated key. */
  isOwnExtensionAction(idempotencyKey: string, target?: ExtensionEchoTarget): boolean {
    if (target === undefined) {
      for (const entry of this.ownActionEchoes) {
        if ((JSON.parse(entry) as string[])[0] === idempotencyKey) return true;
      }
      return false;
    }
    return this.ownActionEchoes.has(echoKey(idempotencyKey)) ||
      this.ownActionEchoes.has(echoKey(idempotencyKey, target));
  }

  // Module-private reset hook: the echo keys are cleared only by the extension
  // action layer when the acting user changes, so the reset is not a member of
  // the public ChatomStore type. See clearExtensionActionEchoes() below.
  static {
    resetOwnActionEchoes = (store) => {
      store.ownActionEchoes.clear();
    };
  }

  // -- members ---------------------------------------------------------------

  /** Insert/replace members of a channel (idempotent by actor identifier). */
  upsertMembers(channelId: ChannelId, members: ChannelMember[]): void {
    if (members.length === 0) {
      return;
    }
    this.signal.update((s) => {
      const byUser = { ...(s.members[channelId] ?? {}) };
      for (const member of members) {
        byUser[actorKey(member.member)] = member;
      }
      return { ...s, members: { ...s.members, [channelId]: byUser } };
    });
  }

  /**
   * Apply a `member.added` broadcast. The payload is thin (`channel_id`,
   * `user_id`, `role`); we synthesize a minimal {@link ChannelMember} so the
   * roster updates live without a refetch.
   */
  applyMemberAdded(
    channelId: ChannelId,
    userId: UserId | ActorRef,
    role: ChannelMember["role"],
  ): void {
    this.signal.update((s) => {
      const byUser = { ...(s.members[channelId] ?? {}) };
      const key = actorKey(userId);
      const existing = byUser[key];
      byUser[key] = existing
        ? { ...existing, role, left_at: null }
        : synthMember(channelId, userId, role);
      return { ...s, members: { ...s.members, [channelId]: byUser } };
    });
  }

  /** Apply a `member.removed` broadcast (idempotent). */
  applyMemberRemoved(channelId: ChannelId, userId: UserId | ActorRef): void {
    this.signal.update((s) => {
      const key = actorKey(userId);
      const byUser = s.members[channelId];
      if (byUser?.[key] === undefined) {
        return s;
      }
      return { ...s, members: { ...s.members, [channelId]: omit(byUser, key) } };
    });
  }

  // -- read cursors ----------------------------------------------------------

  /** Advance the roster watermark; only viewer-specific events/responses supply an exact unread count. */
  applyMessageRead(
    channelId: ChannelId,
    readerId: UserId | ActorRef,
    lastReadMessageId: MessageId | null | undefined,
    unreadCount?: number,
  ): void {
    this.signal.update((s) => {
      const byUser = s.members[channelId];
      const key = actorKey(readerId);
      const existing = byUser?.[key];
      if ((!existing || lastReadMessageId === undefined) && unreadCount === undefined) return s;
      return {
        ...s,
        ...(existing && lastReadMessageId !== undefined ? { members: {
          ...s.members,
          [channelId]: { ...byUser, [key]: { ...existing, last_read_message_id: lastReadMessageId } },
        } } : {}),
        ...(unreadCount !== undefined ? { unreadCounts: {
          ...s.unreadCounts,
          [channelId]: { ...s.unreadCounts?.[channelId], [key]: unreadCount },
        } } : {}),
      };
    });
  }

  // -- ephemeral typing / presence ------------------------------------------

  /** Add a user to a channel's typing set (idempotent). */
  setTyping(channelId: ChannelId, userId: UserId): void {
    this.patchTyping(channelId, userId, true);
  }

  /** Remove a user from a channel's typing set (idempotent). */
  clearTyping(channelId: ChannelId, userId: UserId): void {
    this.patchTyping(channelId, userId, false);
  }

  private patchTyping(channelId: ChannelId, userId: UserId, active: boolean): void {
    this.signal.update((s) => {
      const current = s.typing[channelId] ?? [];
      if (current.includes(userId) === active) return s;
      return {
        ...s,
        typing: {
          ...s.typing,
          [channelId]: active ? [...current, userId] : current.filter((id) => id !== userId),
        },
      };
    });
  }

  /** Replace a channel's online presence set. */
  setPresence(channelId: ChannelId, userIds: UserId[]): void {
    this.presenceSnapshots.get(channelId)?.clear();
    this.presenceSnapshots.delete(channelId);
    this.replacePresence(channelId, userIds);
  }

  /** Apply and buffer a live presence transition. */
  applyPresenceChange(channelId: ChannelId, userId: UserId, online: boolean): void {
    for (const changes of this.presenceSnapshots.get(channelId) ?? []) changes.set(userId, online);
    const current = this.presence(channelId);
    const present = current.includes(userId);
    if (online === present) return;
    this.replacePresence(
      channelId,
      online ? [...current, userId] : current.filter((id) => id !== userId),
    );
  }

  /** Seed presence and replay buffered transitions. */
  seedPresence(channelId: ChannelId, snapshot: Promise<readonly UserId[]>): Unsubscribe {
    const pending = this.presenceSnapshots.get(channelId) ?? new Set<Map<UserId, boolean>>();
    this.presenceSnapshots.set(channelId, pending);
    const changes = new Map<UserId, boolean>();
    pending.add(changes);
    const cancel = () => {
      if (!pending.delete(changes)) return;
      if (pending.size === 0) this.presenceSnapshots.delete(channelId);
    };
    void snapshot.then((online) => {
      if (!pending.has(changes)) return;
      const merged = new Set(online);
      for (const [id, present] of changes) {
        if (present) merged.add(id); else merged.delete(id);
      }
      cancel();
      this.replacePresence(channelId, [...merged]);
    }).catch(cancel);
    return cancel;
  }

  private replacePresence(channelId: ChannelId, userIds: UserId[]): void {
    this.signal.update((s) => ({
      ...s,
      presence: { ...s.presence, [channelId]: [...userIds] },
    }));
  }

  /** Subscribe to the whole state. */
  subscribe(listener: (state: NormalizedState) => void): () => void {
    return this.signal.subscribe(listener);
  }
}

// ---------------------------------------------------------------------------
// Pure helpers (no `this`) — keep mutators small and the logic testable.
// ---------------------------------------------------------------------------

function orderedMessages(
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

function toStored(message: Message): StoredMessage {
  return { ...message };
}

function synthMember(
  channelId: ChannelId,
  userId: UserId | ActorRef,
  role: ChannelMember["role"],
): ChannelMember {
  return {
    channel_id: channelId,
    member: typeof userId === "string" ? { type: "user", id: userId } : userId,
    role,
    notifications: true,
    joined_at: new Date().toISOString(),
    left_at: null,
    muted_until: null,
    last_read_at: null,
    last_read_message_id: null,
  };
}

function normCap(n: number | undefined): number | undefined {
  return n !== undefined && n >= 1 && Number.isFinite(n) ? Math.floor(n) : undefined;
}

function echoKey(key: string, target?: ExtensionEchoTarget): string {
  return JSON.stringify(target ? [key, target.channelId, target.messageId, target.instanceId] : [key]);
}

function indexMessageClientId(index: Map<string, MessageId>, message: StoredMessage): void {
  if (message._local?.clientMessageId !== undefined) {
    index.set(message._local.clientMessageId, message.id);
  }
  if (message.client_message_id !== null) {
    index.set(message.client_message_id, message.id);
  }
}

function unindexMessageClientId(index: Map<string, MessageId> | undefined, message: StoredMessage): void {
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

function clearPendingPlaceholder(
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
function insertMessagesBatch(
  state: NormalizedState,
  channelId: ChannelId,
  messages: StoredMessage[],
  maxMessages: number | undefined,
  replace: boolean,
  clientIdIndex: Map<string, MessageId>,
): NormalizedState {
  const nextById: Record<MessageId, StoredMessage> = replace ? {} : { ...(state.messages[channelId] ?? {}) };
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
    ...(nextIds !== undefined ? { messageIds: { ...state.messageIds, [channelId]: nextIds } } : {}),
  };
}

const tsCache = new WeakMap<StoredMessage, number>();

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
    const cmp = keyTs !== otherTs ? otherTs - keyTs : keyId < other.id ? 1 : keyId > other.id ? -1 : 0;
    if (cmp < 0) hi = mid;
    else lo = mid + 1;
  }
  result.splice(lo, 0, keyId);
}

/** Evict oldest settled messages beyond `maxMessages` while keeping pending/failed rows. */
function trimWindowInPlace(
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

function addBounded(set: Set<string>, value: string, cap: number): void {
  if (set.has(value)) return;
  set.add(value);
  if (set.size > cap) {
    for (const oldest of set) {
      set.delete(oldest);
      break;
    }
  }
}

function removeMessageFrom(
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
    messageIds: { ...state.messageIds, [channelId]: (state.messageIds[channelId] ?? []).filter((id) => id !== messageId) },
  };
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

function omit<T>(record: Record<string, T> | undefined, key: string): Record<string, T> {
  if (record?.[key] === undefined) {
    return record ?? {};
  }
  const rest = { ...record };
  Reflect.deleteProperty(rest, key);
  return rest;
}

function shallowArrayEquals<T>(a: readonly T[], b: readonly T[]): boolean {
  if (a === b) {
    return true;
  }
  if (a.length !== b.length) {
    return false;
  }
  for (let i = 0; i < a.length; i += 1) {
    if (a[i] !== b[i]) {
      return false;
    }
  }
  return true;
}

/**
 * @internal Forget the store's locally initiated extension echo keys when its
 * acting user changes. Deliberately a module function, not a ChatomStore
 * member, and not re-exported from the package entrypoint.
 */
export function clearExtensionActionEchoes(store: ChatomStore): void {
  resetOwnActionEchoes(store);
}

export function actorKey(actor: ActorRef | string): string {
  return typeof actor === "string"
    ? `user:${actor}`
    : `${actor.type}:${actor.id}`;
}

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
