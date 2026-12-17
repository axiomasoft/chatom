/**
 * `ChatomChat` — the headless reactive facade.
 *
 * Wires the three realtime pieces together over the REST client:
 *   ChatomClient (REST) + ChatomStore (normalized signal) + ChatomTransport (WS).
 *
 * It is framework-agnostic on purpose: Vue composables / React hooks wrap
 * this object's signals, they do not re-implement it. Public surface:
 *
 *   chat.connect()                  — open the transport, arm reconnect-reconcile
 *   chat.channels.watch()           — load the channel list + subscribe to its signal
 *   chat.channel(id)                — a per-channel handle:
 *      .messages / .watchMessages() — store slice + first page + live subscription
 *      .loadMore()                  — older page via cursor, merged without dups
 *      .send(text | input)          — optimistic send + reconcile
 *      .react / .unreact / .pin …   — REST passthroughs that the store also reflects live
 *      .markRead / .startTyping …
 *   chat.disconnect()
 */

import type { ChatomClient } from "./client.js";
import type {
  Channel,
  ChannelId,
  ChannelMember,
  MessageId,
  Message,
  SendMessageInput,
  UserId,
} from "./types.js";
import {
  ChatomStore,
  type ChannelCursor,
  type StoredMessage,
  type NormalizedState,
} from "./store.js";
import {
  channelName,
  userChannelName,
  NullTransport,
  type ChatomTransport,
  type Unsubscribe,
} from "./transport.js";
import { editDocumentText } from "./documentEdit.js";
import { KNOWN_EVENT_TYPES, type ChatomEvent } from "../generated/events.js";
import { MessageHydrator } from "./hydration.js";
import { applyEvent, isChatomEnvelope } from "./realtime.js";
import {
  BackoffScheduler,
  retryOptimistic,
  sendOptimistic,
  type BackoffOptions,
  type ClientMessageIdFactory,
  type OptimisticSend,
} from "./optimistic.js";
import {
  dispatchExtensionAction,
  invalidateExtensionActions,
  type ExtensionActionDispatch,
  type ExtensionActionOptions,
} from "./extensionActions.js";
import type { ReadableSignal } from "./signal.js";

/** Construction options for {@link ChatomChat}. */
export interface ChatomChatOptions {
  /** The REST client. */
  client: ChatomClient;
  onNotice?: (event: string, payload: unknown) => void;
  onUnknownEvent?: (event: import("../generated/events.js").UnknownChatomEvent) => void;
  /** The realtime transport. Defaults to {@link NullTransport} ("no realtime"). */
  transport?: ChatomTransport;
  /**
   * The acting user's id — authors optimistic placeholders and identifies "me".
   * Required for `send()`; can be set later via {@link ChatomChat.setUser}.
   */
  userId?: UserId;
  /** Default space threaded into every REST call and into the realtime channel names. */
  space?: string;
  /** Tenant of the host (the server's `TenantContext`): realtime channel names start with `chatom.tenant.{tenant}.` inside it. */
  tenant?: string;
  /** Reconnect backoff configuration. */
  backoff?: BackoffOptions;
  /** Pre-seeded store (tests / SSR hydration). */
  store?: ChatomStore;
  /** Override the optimistic id factory (tests). */
  generateId?: ClientMessageIdFactory;
  /** Bounded recovery window and explicit history page size. */
  pageSize?: number;
  /** Optional cap on retained settled messages per channel in the store. */
  maxMessagesPerChannel?: number;
}

/** The channel-list sub-facade. */
export interface ChannelsFacade {
  /**
   * Load the channel list into the store and return a signal of it plus an
   * unsubscribe. Newly-listed channels extend the order.
   */
  watch(): Promise<{
    channels: ReadableSignal<Channel[]>;
    unsubscribe: Unsubscribe;
  }>;
  /** A signal of the current channel list (no fetch). */
  signal(): ReadableSignal<Channel[]>;
}

// Read tokens are private to this module so channel handles can share lifecycle fencing without new public API.
const readVersions = new WeakMap<ChatomChat, Map<ChannelId, object>>();
const historyVersions = new WeakMap<ChatomChat, Map<ChannelId, object>>();
const channelListings = new WeakMap<ChatomChat, (next?: Promise<void>) => void>();
function currentRead(chat: ChatomChat, channelId: ChannelId): () => boolean {
  const channels = readVersions.get(chat) ?? new Map<ChannelId, object>();
  readVersions.set(chat, channels);
  const version = channels.get(channelId) ?? {};
  channels.set(channelId, version);
  return () => readVersions.get(chat) === channels && channels.get(channelId) === version;
}
function currentHistoryRead(chat: ChatomChat, channelId: ChannelId): () => boolean {
  const isCurrentWatch = currentRead(chat, channelId);
  const channels = historyVersions.get(chat) ?? new Map<ChannelId, object>();
  historyVersions.set(chat, channels);
  const version = {};
  channels.set(channelId, version);
  return () =>
    isCurrentWatch() &&
    historyVersions.get(chat) === channels &&
    channels.get(channelId) === version;
}

/**
 * The headless reactive chat facade. One instance per logged-in actor; holds the
 * store, owns realtime subscriptions and reconnect reconciliation.
 */
export class ChatomChat {
  readonly client: ChatomClient;
  readonly store: ChatomStore;
  readonly transport: ChatomTransport;

  readonly channels: ChannelsFacade;

  private readonly onNotice: ChatomChatOptions["onNotice"];
  private readonly space: string | undefined;
  private readonly tenant: string | undefined;
  private readonly pageSize: number;
  private readonly generateId: ClientMessageIdFactory | undefined;
  private readonly backoff: BackoffScheduler;
  private userId: UserId | undefined;
  private actorVersion = 0;
  private actorLifetime = new AbortController();
  private actorTransitions = 0;

  /** Channels we hold a live realtime subscription for → its teardown. */
  private readonly channelSubs = new Map<ChannelId, Unsubscribe>();

  /** Open watch() calls per channel. The Echo subscription stays until the last one releases. */
  private readonly channelWatchers = new Map<ChannelId, number>();
  private readonly lifecycleSubs: Unsubscribe[] = [];
  private userSubscription: Unsubscribe | null = null;
  private readonly recoveryRequests = new Map<ChannelId, Promise<void>>();
  private readonly recoveryBuffers = new Map<
    ChannelId,
    { event: string; payload: unknown }[]
  >();
  private readonly checkpoints = new Map<ChannelId, string>();
  private readonly hydrator: MessageHydrator;
  private detachHydrator: (() => void) | null = null;

  constructor(options: ChatomChatOptions) {
    this.client = options.client;
    this.onNotice = options.onNotice;
    this.store = options.store ?? new ChatomStore(undefined, { maxMessagesPerChannel: options.maxMessagesPerChannel });
    this.transport = options.transport ?? new NullTransport();
    this.space = this.client.context.space(options.space);
    this.tenant = options.tenant;
    this.pageSize = options.pageSize ?? 50;
    this.generateId = options.generateId;
    this.userId = options.userId;
    this.backoff = new BackoffScheduler(options.backoff);

    if (options.onUnknownEvent) this.store.onUnknownEvent(options.onUnknownEvent);
    this.hydrator = new MessageHydrator(this.client, this.store, this.space);
    this.detachHydrator = this.hydrator.attach();

    this.channels = {
      watch: () => this.watchChannels(),
      signal: () => this.store.selectChannels(),
    };
  }

  /** Set the actor identifier; pending extension actions reject when the actor changes. Already-sent requests may still commit. */
  setUser(userId: UserId): void {
    if (this.userId === userId) return;
    this.actorTransitions += 1;
    try {
      this.actorVersion += 1;
      const previousActor = this.actorLifetime;
      this.actorLifetime = new AbortController();
      previousActor.abort();
      stopChannelListing(this);
      historyVersions.delete(this);
      this.checkpoints.clear();
      this.hydrator.cancelAll();
      for (const channelId of this.recoveryBuffers.keys()) this.store.requireRecovery(channelId);
      this.recoveryRequests.clear();
      this.recoveryBuffers.clear();
      invalidateExtensionActions(this.store);
      this.userSubscription?.();
      this.userSubscription = null;
      this.userId = userId;
      if (this.lifecycleSubs.length > 0 || this.channelSubs.size > 0) this.subscribeUser();
    } finally {
      this.actorTransitions -= 1;
      if (this.actorTransitions === 0) {
        const actorVersion = this.actorVersion;
        void Promise.resolve().then(() => {
          if (this.actorVersion !== actorVersion) return;
          for (const channelId of this.channelSubs.keys()) {
            if (this.store.recovery(channelId) === "gap") {
              void this.recoverChannel(channelId).catch(() => { /* Leave the gap for a later retry. */ });
            }
          }
        });
      }
    }
  }

  /**
   * Open the transport and arm authoritative recovery for watched channels.
   */
  connect(): void {
    if (this.lifecycleSubs.length > 0) return;
    this.detachHydrator ??= this.hydrator.attach();
    this.subscribeUser();
    this.lifecycleSubs.push(
      this.transport.onReconnect(() => {
        this.backoff.reset();
        void this.reconcileAllWatched();
      }),
    );
    this.transport.connect();
  }

  /** Tear down all subscriptions and close the transport. */
  disconnect(): void {
    stopChannelListing(this);
    readVersions.delete(this);
    historyVersions.delete(this);
    for (const unsub of this.channelSubs.values()) {
      unsub();
    }
    this.channelSubs.clear();
    this.channelWatchers.clear();
    this.userSubscription?.();
    this.userSubscription = null;
    this.recoveryBuffers.clear();
    this.recoveryRequests.clear();
    this.checkpoints.clear();
    for (const unsub of this.lifecycleSubs) {
      unsub();
    }
    this.lifecycleSubs.length = 0;
    this.backoff.cancel();
    this.detachHydrator?.();
    this.detachHydrator = null;
    this.transport.disconnect();
  }

  /** A handle for one channel's reactive state + actions. */
  channel(channelId: ChannelId): ChannelHandle {
    return new ChannelHandle(this, channelId);
  }

  /** Subscribe to the whole normalized state (adapters that want everything). */
  subscribe(listener: (state: NormalizedState) => void): Unsubscribe {
    return this.store.subscribe(listener);
  }

  // -- internals (used by ChannelHandle) ------------------------------------

  /** @internal */
  get effectiveSpace(): string | undefined {
    return this.space;
  }

  /** @internal */
  get effectiveTenant(): string | undefined {
    return this.tenant;
  }

  /** @internal */
  get effectivePageSize(): number {
    return this.pageSize;
  }

  /** @internal */
  get effectiveUserId(): UserId | undefined {
    return this.userId;
  }

  /** @internal */
  get currentActorVersion(): number {
    return this.actorVersion;
  }

  /** @internal Lifetime of the current actor generation. */
  get currentActorSignal(): AbortSignal {
    return this.actorLifetime.signal;
  }

  /** @internal Recover gaps detected after an action has left the realtime callback. */
  recoverActionGap(channelId: ChannelId, actorVersion: number): void {
    if (this.actorTransitions > 0 || this.actorVersion !== actorVersion || !this.channelSubs.has(channelId)) return;
    const isCurrent = currentRead(this, channelId);
    const alreadyRecovering = this.recoveryRequests.has(channelId);
    void this.recoverChannel(channelId).then(() => {
      if (!alreadyRecovering || !isCurrent() || this.actorVersion !== actorVersion || !this.channelSubs.has(channelId)) return;
      this.store.requireRecovery(channelId);
      return this.recoverChannel(channelId);
    }).catch(() => { /* Leave the gap for a later retry. */ });
  }

  /** @internal */
  get idFactory(): ClientMessageIdFactory | undefined {
    return this.generateId;
  }

  /**
   * Ensure a live realtime subscription exists for a channel. Idempotent — a
   * second call returns the existing teardown without re-subscribing.
   * @internal
   */
  ensureChannelSubscription(channelId: ChannelId): void {
    if (this.channelSubs.has(channelId)) {
      return;
    }
    this.subscribeUser();
    this.channelSubs.set(
      channelId,
      this.transport.subscribe(
        channelName(channelId, this.space, this.tenant),
        (event, payload) => {
          if (isChatomEnvelope(payload) && payload.chatomspace !== (this.space ?? "default")) return;
          const buffer = this.recoveryBuffers.get(channelId);
          if (buffer) {
            buffer.push({ event, payload });
            return;
          }
          applyEvent(this.store, channelId, event, payload, this.onNotice);
          if (this.store.recovery(channelId) === "gap") {
            void this.recoverChannel(channelId).catch(() => {
              // The gap flag remains set so the next reconnect or notice retries.
            });
          }
        },
      ),
    );
  }

  /**
   * Count one live watch. A second watch shares the subscription the first one opened.
   * @internal
   */
  acquireChannelWatch(channelId: ChannelId): void {
    this.ensureChannelSubscription(channelId);
    this.channelWatchers.set(channelId, (this.channelWatchers.get(channelId) ?? 0) + 1);
  }

  /**
   * Release one watch. The subscription drops when no watch remains.
   * @internal
   */
  releaseChannelWatch(channelId: ChannelId): void {
    const count = this.channelWatchers.get(channelId) ?? 0;
    if (count > 1) {
      this.channelWatchers.set(channelId, count - 1);
      return;
    }
    this.channelWatchers.delete(channelId);
    this.releaseChannelSubscription(channelId);
  }

  /** Drop a channel's realtime subscription. @internal */
  releaseChannelSubscription(channelId: ChannelId): void {
    const unsub = this.channelSubs.get(channelId);
    if (unsub) {
      const discardedRecovery = this.recoveryBuffers.has(channelId);
      this.channelSubs.delete(channelId);
      this.recoveryRequests.delete(channelId);
      this.recoveryBuffers.delete(channelId);
      readVersions.get(this)?.delete(channelId);
      historyVersions.get(this)?.delete(channelId);
      unsub();
      if (discardedRecovery) this.store.requireRecovery(channelId);
    }
  }

  private async watchChannels(): Promise<{
    channels: ReadableSignal<Channel[]>;
    unsubscribe: Unsubscribe;
  }> {
    // All consumers waiting on the same actor follow the newest reload, including its errors.
    const previous = channelListings.get(this);
    const current = new Promise<void>((resolve, reject) => {
      channelListings.set(this, resolve);
      const active = () => channelListings.get(this) === resolve;
      void loadChannelPages(this, active).then(resolve, reject).finally(() => {
        if (active()) channelListings.delete(this);
      });
    });
    previous?.(current);
    await current;
    return {
      channels: this.store.selectChannels(),
      unsubscribe: () => { /* No operation is required for this lifecycle callback. */ },
    };
  }

  /** Viewer-scoped facts (including delete-for-self) arrive on the actor's private channel. */
  private subscribeUser(): void {
    if (this.userSubscription !== null || this.userId === undefined) return;
    this.userSubscription = this.transport.subscribe(
      userChannelName({ type: "user", id: this.userId }, this.tenant),
      (event, payload) => {
        if (!isChatomEnvelope(payload) || payload.chatomspace !== (this.space ?? "default")) return;
        const data = payload.data;
        if (typeof data !== "object" || data === null || !("channel_id" in data) || typeof data.channel_id !== "string") return;
        const channelId = data.channel_id;
        if (!this.channelSubs.has(channelId)) return;
        const buffer = this.recoveryBuffers.get(channelId);
        if (buffer) {
          buffer.push({ event, payload });
          return;
        }
        applyEvent(this.store, channelId, event, payload, this.onNotice);
        if (this.store.recovery(channelId) === "gap") {
          void this.recoverChannel(channelId).catch(() => { /* Retain the gap until the next refresh. */ });
        }
      },
    );
  }

  /** Replace each watched channel from a membership-checked snapshot. */
  private async reconcileAllWatched(): Promise<void> {
    const channelIds = [...this.channelSubs.keys()];
    await Promise.all(
      channelIds.map((channelId) =>
        this.recoverChannel(channelId).catch(() => {
          // Best-effort: a failed reconcile must not break others.
        }),
      ),
    );
  }

  /** @internal Subscribe first, then buffer notices while fetching replacement. */
  recoverChannel(channelId: ChannelId): Promise<void> {
    if (this.actorTransitions > 0) return Promise.reject(new Error("Actor change in progress."));
    const current = this.recoveryRequests.get(channelId);
    if (current) return current;
    const isCurrentRead = currentRead(this, channelId);
    const actorVersion = this.actorVersion;
    const isCurrent = () => isCurrentRead() && this.actorVersion === actorVersion;
    const buffer: { event: string; payload: unknown }[] = [];
    this.recoveryBuffers.set(channelId, buffer);
    let completed = false;
    const request = (async () => {
      const snapshot = await this.client.channels.recover(channelId, {
        limit: this.pageSize,
        ...(this.space !== undefined ? { space: this.space } : {}),
        ...(this.checkpoints.has(channelId)
          ? { checkpoint: required(this.checkpoints.get(channelId)) }
          : {}),
      });
      if (!isCurrent()) return;
      this.checkpoints.set(channelId, snapshot.checkpoint);
      historyVersions.get(this)?.delete(channelId);
      const clear = snapshot.disposition === "clear" || snapshot.channel === null;
      if (clear) {
        this.hydrator.cancelChannel(channelId);
        readVersions.get(this)?.delete(channelId);
        this.recoveryRequests.delete(channelId);
        this.recoveryBuffers.delete(channelId);
        this.channelWatchers.delete(channelId);
        this.releaseChannelSubscription(channelId);
      }
      this.store.replaceRecoverySnapshot(channelId, snapshot);
      if (clear || !isCurrent()) return;
      this.recoveryBuffers.delete(channelId);
      let needsRefresh = false;
      for (const notice of buffer) {
        if (!isCurrent()) return;
        if (unorderedDurableNotice(notice.event, notice.payload)) {
          needsRefresh = true;
          continue;
        }
        applyEvent(this.store, channelId, notice.event, notice.payload, this.onNotice);
      }
      if (needsRefresh) this.store.requireRecovery(channelId);
      completed = true;
    })();
    this.recoveryRequests.set(channelId, request);
    void request
      .finally(() => {
        if (this.recoveryRequests.get(channelId) !== request) return;
        this.recoveryBuffers.delete(channelId);
        this.recoveryRequests.delete(channelId);
        if (!completed && isCurrent() && (buffer.length > 0 || this.channelSubs.has(channelId))) {
          this.store.requireRecovery(channelId);
        }
        if (
          isCurrent() &&
          completed &&
          this.store.recovery(channelId) === "gap" &&
          this.channelSubs.has(channelId)
        ) {
          void this.recoverChannel(channelId).catch(() => { /* No operation is required for this lifecycle callback. */ });
        }
      })
      .catch(() => { /* No operation is required for this lifecycle callback. */ });
    return request;
  }
}

function stopChannelListing(chat: ChatomChat): void {
  channelListings.get(chat)?.();
  channelListings.delete(chat);
}

async function loadChannelPages(chat: ChatomChat, active: () => boolean): Promise<void> {
  const seen = new Set<string>();
  const space = chat.effectiveSpace;
  let cursor: string | undefined;
  do {
    const page = await chat.client.channels.list({
      ...(space !== undefined ? { space } : {}),
      ...(cursor !== undefined ? { cursor } : {}),
    });
    if (!active()) return;
    chat.store.upsertChannels(page.data);
    cursor = page.meta.next_cursor ?? undefined;
    if (cursor !== undefined) {
      if (seen.has(cursor)) throw new Error("Channel pagination repeated a cursor.");
      seen.add(cursor);
    }
  } while (cursor !== undefined && active());
}

async function loadHistoryPage(chat: ChatomChat, id: ChannelId, cursor: string | null): Promise<boolean> {
  const isCurrent = currentHistoryRead(chat, id);
  const page = await chat.client.messages.list(id, {
    limit: chat.effectivePageSize,
    ...(cursor !== null ? { cursor } : {}),
    ...(chat.effectiveSpace !== undefined ? { space: chat.effectiveSpace } : {}),
  });
  if (!isCurrent()) return false;
  chat.store.upsertMessages(id, page.data);
  // Synchronous message listeners can release the watch or start another read.
  if (!isCurrent()) return false;
  const nextCursor = page.meta.next_cursor ?? null;
  chat.store.setCursor(id, { nextCursor, hasMore: nextCursor !== null, loaded: true });
  return page.data.length > 0;
}

function unorderedDurableNotice(event: string, payload: unknown): boolean {
  if (!isChatomEnvelope(payload) || !KNOWN_EVENT_TYPES.includes(payload.type as ChatomEvent["type"]) || !/^(chatom\.)?(reaction\.|member\.|message\.|extension\.|channel\.)/.test(payload.type)) {
    return false;
  }
  if (typeof payload !== "object") return true;
  const envelope = payload as Record<string, unknown>;
  return (
    typeof envelope.chatomrevision !== "number" &&
    typeof envelope.chatomposition !== "number"
  );
}

/**
 * Per-channel handle: a reactive slice of the store plus the channel's actions.
 * Cheap to construct — it holds no state of its own beyond the channel id.
 */
export class ChannelHandle {
  constructor(
    private readonly chat: ChatomChat,
    readonly id: ChannelId,
  ) {}

  /** A signal of this channel's messages (newest-first). */
  get messages(): ReadableSignal<readonly StoredMessage[]> {
    return this.chat.store.selectMessages(this.id);
  }

  /** A signal of this channel's typing user ids. */
  get typing(): ReadableSignal<readonly UserId[]> {
    return this.chat.store.selectTyping(this.id);
  }

  /** A signal of this channel's online presence ids. */
  get presence(): ReadableSignal<readonly UserId[]> {
    return this.chat.store.selectPresence(this.id);
  }

  /** A signal of this channel's cursor/pagination state. */
  get cursor(): ReadableSignal<ChannelCursor> {
    return this.chat.store.selectCursor(this.id);
  }

  /** The current member roster (snapshot). */
  members(): ChannelMember[] {
    return this.chat.store.members(this.id);
  }

  /**
   * Subscribe, buffer live notices, install a snapshot, then replay newer notices.
   */
  async watch(): Promise<{
    messages: ReadableSignal<readonly StoredMessage[]>;
    unsubscribe: Unsubscribe;
  }> {
    const isCurrent = currentRead(this.chat, this.id);
    this.chat.acquireChannelWatch(this.id);
    try {
      await this.chat.recoverChannel(this.id);
    } catch (error) {
      if (isCurrent()) this.chat.releaseChannelWatch(this.id);
      throw error;
    }
    let released = false;
    return {
      messages: this.messages,
      unsubscribe: () => {
        if (released) return;
        released = true;
        if (isCurrent()) this.chat.releaseChannelWatch(this.id);
      },
    };
  }

  /** Load the first (newest) history page and set the cursor. */
  async loadFirstPage(): Promise<void> {
    await loadHistoryPage(this.chat, this.id, null);
  }

  /**
   * Load the next older page via the stored cursor and merge it (dedup by id).
   * No-op (returns `false`) when there is no more history.
   */
  async loadMore(): Promise<boolean> {
    const current = this.chat.store.cursor(this.id);
    if (current.loaded && !current.hasMore) {
      return false;
    }
    return loadHistoryPage(this.chat, this.id, current.nextCursor);
  }

  /**
   * Send a message optimistically. Accepts a plain string (becomes `{ body }`)
   * or a full {@link SendMessageInput}. Requires a known actor identifier.
   */
  send(input: string | SendMessageInput): OptimisticSend {
    const userId = this.chat.effectiveUserId;
    if (userId === undefined) {
      throw new Error(
        "ChatomChat.send requires an actor identifier. Pass `userId` to the options or call setUser().",
      );
    }
    const payload: SendMessageInput =
      typeof input === "string" ? { body: input } : input;

    return sendOptimistic(this.chat.client, this.chat.store, this.id, payload, {
      senderId: userId,
      ...(this.chat.idFactory !== undefined
        ? { generateId: this.chat.idFactory }
        : {}),
      ...(this.chat.effectiveSpace !== undefined
        ? { space: this.chat.effectiveSpace }
        : {}),
    });
  }

  /** Retry a previously-failed optimistic message by its local id. */
  retry(localId: string): OptimisticSend | undefined {
    const userId = this.chat.effectiveUserId;
    if (userId === undefined) {
      throw new Error("ChatomChat.retry requires an actor identifier.");
    }
    return retryOptimistic(
      this.chat.client,
      this.chat.store,
      this.id,
      localId,
      {
        senderId: userId,
        ...(this.chat.idFactory !== undefined
          ? { generateId: this.chat.idFactory }
          : {}),
        ...(this.chat.effectiveSpace !== undefined
          ? { space: this.chat.effectiveSpace }
          : {}),
      },
    );
  }

  /**
   * Add a reaction. The REST call is idempotent; the store also updates live off
   * the `reaction.added` broadcast, so we let the broadcast drive the summary and
   * only await the REST acknowledgement here.
   */
  async react(messageId: MessageId, emoji: string): Promise<void> {
    await this.chat.client.reactions.add(
      messageId,
      { emoji },
      this.spaceOpts(),
    );
  }

  /** Remove a reaction (REST; store reflects the `reaction.removed` broadcast). */
  async unreact(messageId: MessageId, emoji: string): Promise<void> {
    await this.chat.client.reactions.remove(
      messageId,
      { emoji },
      this.spaceOpts(),
    );
  }

  /**
   * Dispatch an optimistic action and reconcile its actor projection. A crossed
   * update triggers receipt-only replay; failed confirmation marks recovery.
   */
  extensionAction(
    messageId: MessageId,
    instanceId: string,
    options: ExtensionActionOptions,
  ): ExtensionActionDispatch {
    const actorVersion = this.chat.currentActorVersion;
    return dispatchExtensionAction(
      this.chat.client,
      this.chat.store,
      this.id,
      messageId,
      instanceId,
      {
        ...options,
        ...(this.chat.effectiveSpace !== undefined &&
        options.space === undefined
          ? { space: this.chat.effectiveSpace }
          : {}),
      },
      () => { this.chat.recoverActionGap(this.id, actorVersion); },
      () => this.chat.currentActorVersion === actorVersion,
    );
  }

  /** Pin a message (REST). */
  async pin(messageId: MessageId): Promise<void> {
    await this.chat.client.pins.pin(messageId, this.spaceOpts());
  }

  /** Unpin a message (REST). */
  async unpin(messageId: MessageId): Promise<void> {
    await this.chat.client.pins.unpin(messageId, this.spaceOpts());
  }

  /** Edit a message (REST; store reflects the `message.updated` broadcast). */
  async edit(messageId: MessageId, body: string): Promise<Message> {
    const message = this.chat.store.snapshot().messages[this.id]?.[messageId];
    const content = message?.content;
    return this.chat.client.messages.edit(
      messageId,
      {
        ...(content === undefined || content === null
          ? { body }
          : { content: editDocumentText(content, message?.body ?? "", body) }),
        revision: this.messageRevision(messageId),
      },
      this.spaceOpts(),
    );
  }

  /** Delete a message (REST; store reflects the `message.deleted` broadcast). */
  async deleteMessage(
    messageId: MessageId,
    scope?: "self" | "everyone",
  ): Promise<void> {
    await this.chat.client.messages.delete(messageId, {
      revision: this.messageRevision(messageId),
      ...(scope !== undefined ? { scope } : {}),
      ...this.spaceOpts(),
    });
  }

  private messageRevision(messageId: MessageId): number {
    const revision =
      this.chat.store.snapshot().messages[this.id]?.[messageId]?.revision;
    if (revision === undefined) {
      throw new Error(
        `Message ${messageId} has no revision in the channel store.`,
      );
    }
    return revision;
  }

  /** Advance the watermark (REST; store reflects the `message.read` broadcast). */
  async markRead(upTo?: MessageId): Promise<void> {
    const result = await this.chat.client.reads.mark(
      this.id,
      upTo !== undefined ? { up_to: upTo } : {},
      this.spaceOpts(),
    );
    const me = this.chat.effectiveUserId;
    if (me !== undefined) {
      // The read response supplies a count, not the committed watermark (a stale upTo may be a no-op).
      this.chat.store.applyMessageRead(this.id, me, undefined, result.unread_count);
    }
  }

  /** Signal typing start (REST → presence broadcast). */
  async startTyping(): Promise<void> {
    await this.chat.client.typing.start(this.id, this.spaceOpts());
  }

  /** Signal typing stop (REST → presence broadcast). */
  async stopTyping(): Promise<void> {
    await this.chat.client.typing.stop(this.id, this.spaceOpts());
  }

  /** Apply a single raw broadcast event to the store (escape hatch / tests). */
  applyEvent(event: string, payload: unknown): void {
    if (isChatomEnvelope(payload) && payload.type === "chatom.message.created" &&
      payload.chatomspace !== (this.chat.effectiveSpace ?? "default")) return;
    applyEvent(this.chat.store, this.id, event, payload);
  }

  /** The presence channel name this channel's typing events arrive on. */
  presenceChannel(): string {
    return channelName(this.id, this.chat.effectiveSpace, this.chat.effectiveTenant);
  }

  private spaceOpts(): { space?: string } {
    return this.chat.effectiveSpace !== undefined
      ? { space: this.chat.effectiveSpace }
      : {};
  }
}

/** Convenience factory mirroring {@link createChatomClient}. */
export function createChatomChat(options: ChatomChatOptions): ChatomChat {
  return new ChatomChat(options);
}

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
