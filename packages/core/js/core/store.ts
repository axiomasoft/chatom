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
import {
  clearRegisteredOwnActionEchoes,
  EventDedupTracker,
  registerDedupTracker,
  type ExtensionEchoTarget,
} from "./store/eventDedup.js";
import {
  clearPendingPlaceholder,
  EMPTY_MESSAGES,
  insertMessagesBatch,
  normCap,
  omit,
  orderedMessages,
  rebuildClientIdIndex,
  removeMessageFrom,
  required,
  toStored,
} from "./store/messageWindow.js";
import { PresenceBuffer } from "./store/presenceBuffer.js";
import { projectRecoverySnapshot } from "./store/recoveryProjection.js";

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

/**
 * The normalized store: a signal of {@link NormalizedState} plus typed,
 * idempotent mutators and granular selectors. Realtime, optimistic and REST
 * layers all funnel their changes through these mutators, so dedup/reconcile
 * logic lives in exactly one place.
 */
export class ChatomStore {
  private readonly signal: Signal<NormalizedState>;
  private readonly dedup = new EventDedupTracker();
  private readonly presenceBuffer = new PresenceBuffer();
  private readonly unknownEventHandlers = new Set<(event: UnknownChatomEvent) => void>();
  private readonly lastChannelPosition = new Map<string, number>();
  private readonly recoveryByChannel = new Map<string, "current" | "gap">();
  private messageHydration: MessageHydrationRequest | null = null;
  private readonly clientIdIndex = new Map<ChannelId, Map<string, MessageId>>();
  private readonly maxMessagesPerChannel: number | undefined;

  constructor(initial: NormalizedState = emptyState(), options: ChatomStoreOptions = {}) {
    this.signal = createSignal(initial);
    this.maxMessagesPerChannel = normCap(options.maxMessagesPerChannel);
    registerDedupTracker(this, this.dedup);
    for (const [channelId, byId] of Object.entries(initial.messages)) {
      rebuildClientIdIndex(this.channelClientIdIndex(channelId), byId);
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
    this.presenceBuffer.clearChannel(channelId);
    this.lastChannelPosition.delete(channelId);
    this.recoveryByChannel.delete(channelId);
    this.clientIdIndex.delete(channelId);
    this.dedup.clearChannelDeleted(channelId);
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
    if (this.dedup.isMessageDeleted(message.channel_id, message.id)) return;
    this.insertBatch(message.channel_id, [toStored(message)], false);
  }

  /** Insert/merge a page of server messages (history load) in a single batched state transition. */
  upsertMessages(channelId: ChannelId, messages: Message[]): void {
    if (messages.length === 0) return;
    const items: StoredMessage[] = [];
    for (const message of messages) {
      if (!this.dedup.isMessageDeleted(channelId, message.id)) {
        items.push(toStored(message));
      }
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
      if (this.dedup.isMessageDeleted(channelId, server.id)) return next;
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
    if (this.dedup.isMessageDeleted(channelId, notice.id)) {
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
    return this.dedup.acceptEvent(eventId);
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
      this.dedup.clearMessageDeleted(channelId, message.id);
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
    const index = this.channelClientIdIndex(channelId);
    this.signal.update((state) =>
      projectRecoverySnapshot(
        state,
        channelId,
        snapshot,
        this.maxMessagesPerChannel,
        this.dedup,
        index,
        actorKey,
      ),
    );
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
    if (this.dedup.isMessageDeleted(patch.channel_id, patch.id)) {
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
    this.dedup.markMessageDeleted(channelId, messageId);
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
    if (this.dedup.isMessageDeleted(channelId, messageId)) return;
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
    if (this.dedup.isMessageDeleted(channelId, message.id)) return "deleted";
    const existing = this.signal.get().messages[channelId]?.[message.id];
    if (existing !== undefined && message.revision < existing.revision) return "stale";
    this.insertBatch(channelId, [toStored(message)], false);
    return "applied";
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
      const summary = Object.create(null) as Record<string, number>;
      if (existing.reaction_summary !== null) {
        for (const [key, count] of Object.entries(existing.reaction_summary)) {
          summary[key] = count;
        }
      }
      const previous = Object.hasOwn(summary, emoji) ? (summary[emoji] ?? 0) : 0;
      const nextCount = previous + delta;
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
    this.dedup.markOwnExtensionAction(idempotencyKey, target);
  }

  /** Check whether an extension echo carries a locally initiated key. */
  isOwnExtensionAction(idempotencyKey: string, target?: ExtensionEchoTarget): boolean {
    return this.dedup.isOwnExtensionAction(idempotencyKey, target);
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
    this.presenceBuffer.clearChannel(channelId);
    this.replacePresence(channelId, userIds);
  }

  /** Apply and buffer a live presence transition. */
  applyPresenceChange(channelId: ChannelId, userId: UserId, online: boolean): void {
    this.presenceBuffer.recordLiveChange(channelId, userId, online);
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
    return this.presenceBuffer.seed(channelId, snapshot, (merged) => {
      this.replacePresence(channelId, merged);
    });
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
  clearRegisteredOwnActionEchoes(store);
}

export function actorKey(actor: ActorRef | string): string {
  return typeof actor === "string"
    ? `user:${actor}`
    : `${actor.type}:${actor.id}`;
}
