/**
 * `ChatomChat` — the headless reactive facade (U2, plan §3.1.4).
 *
 * Wires the three U2 pieces together over the U1 REST client:
 *   ChatomClient (REST) + ChatomStore (normalized signal) + ChatomTransport (WS).
 *
 * It is framework-agnostic on purpose: Vue composables / React hooks (U3) wrap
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
  NullTransport,
  type ChatomTransport,
  type Unsubscribe,
} from "./transport.js";
import { applyEvent, bindChannelRealtime } from "./realtime.js";
import {
  BackoffScheduler,
  reconcileChannelAfterReconnect,
  retryOptimistic,
  sendOptimistic,
  type BackoffOptions,
  type ClientMessageIdFactory,
  type OptimisticSend,
} from "./optimistic.js";
import {
  dispatchExtensionAction,
  type ExtensionActionDispatch,
  type ExtensionActionOptions,
} from "./extensionActions.js";
import type { ReadableSignal } from "./signal.js";

/** Construction options for {@link ChatomChat}. */
export interface ChatomChatOptions {
  /** The REST client (U1). */
  client: ChatomClient;
  /** The realtime transport. Defaults to {@link NullTransport} ("no realtime"). */
  transport?: ChatomTransport;
  /**
   * The acting user's id — authors optimistic placeholders and identifies "me".
   * Required for `send()`; can be set later via {@link ChatomChat.setUser}.
   */
  userId?: UserId;
  /** Default panel threaded into every REST call and not into channel names. */
  panel?: string;
  /** Reconnect backoff configuration. */
  backoff?: BackoffOptions;
  /** Pre-seeded store (tests / SSR hydration). */
  store?: ChatomStore;
  /** Override the optimistic id factory (tests). */
  generateId?: ClientMessageIdFactory;
  /** History page size for first load + reconnect reconcile. */
  pageSize?: number;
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

/**
 * The headless reactive chat facade. One instance per logged-in actor; holds the
 * store, owns realtime subscriptions and reconnect reconciliation.
 */
export class ChatomChat {
  readonly client: ChatomClient;
  readonly store: ChatomStore;
  readonly transport: ChatomTransport;

  readonly channels: ChannelsFacade;

  private readonly panel: string | undefined;
  private readonly pageSize: number;
  private readonly generateId: ClientMessageIdFactory | undefined;
  private readonly backoff: BackoffScheduler;
  private userId: UserId | undefined;

  /** Channels we hold a live realtime subscription for → its teardown. */
  private readonly channelSubs = new Map<ChannelId, Unsubscribe>();
  private readonly lifecycleSubs: Unsubscribe[] = [];

  constructor(options: ChatomChatOptions) {
    this.client = options.client;
    this.store = options.store ?? new ChatomStore();
    this.transport = options.transport ?? new NullTransport();
    this.panel = options.panel;
    this.pageSize = options.pageSize ?? 50;
    this.generateId = options.generateId;
    this.userId = options.userId;
    this.backoff = new BackoffScheduler(options.backoff);

    this.channels = {
      watch: () => this.watchChannels(),
      signal: () => this.store.selectChannels(),
    };
  }

  /** Set/replace the acting user id (e.g. after async auth resolution). */
  setUser(userId: UserId): void {
    this.userId = userId;
  }

  /**
   * Open the transport and arm reconnect reconciliation. On every reconnect the
   * freshest history page of each watched channel is reloaded and merged, so a
   * gap in the socket never leaves the store stale.
   */
  connect(): void {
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
    for (const unsub of this.channelSubs.values()) {
      unsub();
    }
    this.channelSubs.clear();
    for (const unsub of this.lifecycleSubs) {
      unsub();
    }
    this.lifecycleSubs.length = 0;
    this.backoff.cancel();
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
  get effectivePanel(): string | undefined {
    return this.panel;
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
    this.channelSubs.set(
      channelId,
      bindChannelRealtime(this.store, this.transport, channelId),
    );
  }

  /** Drop a channel's realtime subscription. @internal */
  releaseChannelSubscription(channelId: ChannelId): void {
    const unsub = this.channelSubs.get(channelId);
    if (unsub) {
      unsub();
      this.channelSubs.delete(channelId);
    }
  }

  private async watchChannels(): Promise<{
    channels: ReadableSignal<Channel[]>;
    unsubscribe: Unsubscribe;
  }> {
    const page = await this.client.channels.list({
      ...(this.panel !== undefined ? { panel: this.panel } : {}),
    });
    this.store.upsertChannels(page.data);
    return {
      channels: this.store.selectChannels(),
      unsubscribe: () => {},
    };
  }

  /** Reload + merge the freshest page for every watched channel. */
  private async reconcileAllWatched(): Promise<void> {
    const channelIds = [...this.channelSubs.keys()];
    await Promise.all(
      channelIds.map((channelId) =>
        reconcileChannelAfterReconnect(this.client, this.store, channelId, {
          limit: this.pageSize,
          ...(this.panel !== undefined ? { panel: this.panel } : {}),
        }).catch(() => {
          // Best-effort: a failed reconcile must not break others.
        }),
      ),
    );
  }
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
   * Load the first history page, subscribe to realtime, and return the messages
   * signal plus an unsubscribe that releases the realtime subscription.
   */
  async watch(): Promise<{
    messages: ReadableSignal<readonly StoredMessage[]>;
    unsubscribe: Unsubscribe;
  }> {
    this.chat.ensureChannelSubscription(this.id);
    await this.loadFirstPage();
    return {
      messages: this.messages,
      unsubscribe: () => this.chat.releaseChannelSubscription(this.id),
    };
  }

  /** Load the first (newest) history page and set the cursor. */
  async loadFirstPage(): Promise<void> {
    const page = await this.chat.client.messages.list(this.id, {
      limit: this.chat.effectivePageSize,
      ...(this.chat.effectivePanel !== undefined
        ? { panel: this.chat.effectivePanel }
        : {}),
    });
    this.chat.store.upsertMessages(this.id, page.data);
    this.chat.store.setCursor(this.id, {
      nextCursor: page.meta.next_cursor,
      hasMore: page.meta.next_cursor !== null,
      loaded: true,
    });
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
    const page = await this.chat.client.messages.list(this.id, {
      limit: this.chat.effectivePageSize,
      ...(current.nextCursor !== null ? { cursor: current.nextCursor } : {}),
      ...(this.chat.effectivePanel !== undefined
        ? { panel: this.chat.effectivePanel }
        : {}),
    });
    this.chat.store.upsertMessages(this.id, page.data);
    this.chat.store.setCursor(this.id, {
      nextCursor: page.meta.next_cursor,
      hasMore: page.meta.next_cursor !== null,
      loaded: true,
    });
    return page.data.length > 0;
  }

  /**
   * Send a message optimistically. Accepts a plain string (becomes `{ body }`)
   * or a full {@link SendMessageInput}. Requires a known user id.
   */
  send(input: string | SendMessageInput): OptimisticSend {
    const userId = this.chat.effectiveUserId;
    if (userId === undefined) {
      throw new Error(
        "ChatomChat.send requires a user id. Pass `userId` to the options or call setUser().",
      );
    }
    const payload: SendMessageInput =
      typeof input === "string" ? { body: input } : input;

    return sendOptimistic(this.chat.client, this.chat.store, this.id, payload, {
      senderId: userId,
      ...(this.chat.idFactory !== undefined ? { generateId: this.chat.idFactory } : {}),
      ...(this.chat.effectivePanel !== undefined ? { panel: this.chat.effectivePanel } : {}),
    });
  }

  /** Retry a previously-failed optimistic message by its local id. */
  retry(localId: string): OptimisticSend | undefined {
    const userId = this.chat.effectiveUserId;
    if (userId === undefined) {
      throw new Error("ChatomChat.retry requires a user id.");
    }
    return retryOptimistic(this.chat.client, this.chat.store, this.id, localId, {
      senderId: userId,
      ...(this.chat.idFactory !== undefined ? { generateId: this.chat.idFactory } : {}),
      ...(this.chat.effectivePanel !== undefined ? { panel: this.chat.effectivePanel } : {}),
    });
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
      this.panelOpts(),
    );
  }

  /** Remove a reaction (REST; store reflects the `reaction.removed` broadcast). */
  async unreact(messageId: MessageId, emoji: string): Promise<void> {
    await this.chat.client.reactions.remove(
      messageId,
      { emoji },
      this.panelOpts(),
    );
  }

  /**
   * Dispatch an interactive extension action (Slice 6b). Applies optimistically
   * to the message's resolved `extensions[]` entry, POSTs to the action endpoint,
   * reconciles from the actor's projected state, and reverts on failure. The
   * actor's own `extension.updated` echo is deduped by `idempotencyKey`. Returns
   * a handle whose `result` settles with the projected `data`.
   */
  extensionAction(
    messageId: MessageId,
    instanceId: string,
    options: ExtensionActionOptions,
  ): ExtensionActionDispatch {
    return dispatchExtensionAction(
      this.chat.client,
      this.chat.store,
      this.id,
      messageId,
      instanceId,
      {
        ...options,
        ...(this.chat.effectivePanel !== undefined && options.panel === undefined
          ? { panel: this.chat.effectivePanel }
          : {}),
      },
    );
  }

  /** Pin a message (REST). */
  async pin(messageId: MessageId): Promise<void> {
    await this.chat.client.pins.pin(messageId, this.panelOpts());
  }

  /** Unpin a message (REST). */
  async unpin(messageId: MessageId): Promise<void> {
    await this.chat.client.pins.unpin(messageId, this.panelOpts());
  }

  /** Edit a message (REST; store reflects the `message.updated` broadcast). */
  async edit(messageId: MessageId, body: string): Promise<Message> {
    return this.chat.client.messages.edit(messageId, { body, revision: this.messageRevision(messageId) }, this.panelOpts());
  }

  /** Delete a message (REST; store reflects the `message.deleted` broadcast). */
  async deleteMessage(
    messageId: MessageId,
    scope?: "self" | "everyone",
  ): Promise<void> {
    await this.chat.client.messages.delete(
      messageId,
      { revision: this.messageRevision(messageId), ...(scope !== undefined ? { scope } : {}), ...this.panelOpts() },
    );
  }

  private messageRevision(messageId: MessageId): number {
    const revision = this.chat.store.snapshot().messages[this.id]?.[messageId]?.revision;
    if (revision === undefined) {
      throw new Error(`Message ${messageId} has no revision in the channel store.`);
    }
    return revision;
  }

  /** Advance the read cursor (REST; store reflects the `message.read` broadcast). */
  async markRead(upTo?: MessageId): Promise<void> {
    await this.chat.client.reads.mark(
      this.id,
      upTo !== undefined ? { up_to: upTo } : {},
      this.panelOpts(),
    );
  }

  /** Signal typing start (REST → presence broadcast). */
  async startTyping(): Promise<void> {
    await this.chat.client.typing.start(this.id, this.panelOpts());
  }

  /** Signal typing stop (REST → presence broadcast). */
  async stopTyping(): Promise<void> {
    await this.chat.client.typing.stop(this.id, this.panelOpts());
  }

  /** Apply a single raw broadcast event to the store (escape hatch / tests). */
  applyEvent(event: string, payload: unknown): void {
    applyEvent(this.chat.store, this.id, event, payload);
  }

  /** The presence channel name this channel's typing events arrive on. */
  presenceChannel(): string {
    return channelName(this.id);
  }

  private panelOpts(): { panel?: string } {
    return this.chat.effectivePanel !== undefined
      ? { panel: this.chat.effectivePanel }
      : {};
  }
}

/** Convenience factory mirroring {@link createChatomClient}. */
export function createChatomChat(options: ChatomChatOptions): ChatomChat {
  return new ChatomChat(options);
}
