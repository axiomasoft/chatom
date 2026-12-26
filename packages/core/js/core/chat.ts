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
import type { ActorRef, Channel, ChannelId, UserId } from "./types.js";
import { ChatomStore, type NormalizedState } from "./store.js";
import {
  channelName,
  userChannelName,
  NullTransport,
  type ChatomTransport,
  type Unsubscribe,
} from "./transport.js";
import { MessageHydrator } from "./hydration.js";
import { isChatomEnvelope } from "./realtime.js";
import {
  BackoffScheduler,
  type BackoffOptions,
  type ClientMessageIdFactory,
} from "./optimistic.js";
import { invalidateExtensionActions } from "./extensionActions.js";
import type { ReadableSignal } from "./signal.js";
import { ChannelHandle } from "./channelHandle.js";
import {
  ChannelRecoveryController,
  type RecoveryControllerHost,
} from "./recoveryController.js";

export { ChannelHandle } from "./channelHandle.js";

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
  /** Typed acting actor identity (takes precedence over `userId`/`actorType`). */
  actor?: ActorRef;
  /** Actor type paired with `userId` and `setUser()` (defaults to `"user"`). */
  actorType?: string;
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
  /** Optional custom channel/user broadcast naming overrides (defaults to built-in channelName/userChannelName). */
  channelNamer?: {
    channel?: (id: ChannelId) => string;
    user?: (actor: ActorRef) => string;
  };
  /** Optional handlers for custom plugin wire events, keyed by event type. */
  eventHandlers?: Record<
    string,
    (event: import("../generated/events.js").UnknownChatomEvent, store: ChatomStore) => void
  >;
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

  private readonly space: string | undefined;
  private readonly tenant: string | undefined;
  private readonly pageSize: number;
  private readonly generateId: ClientMessageIdFactory | undefined;
  private readonly channelNamer: ChatomChatOptions["channelNamer"];
  private readonly eventHandlers: ChatomChatOptions["eventHandlers"];
  private readonly backoff: BackoffScheduler;
  private actor: ActorRef | undefined;
  private actorType: string;
  private actorVersion = 0;
  private actorTransitions = 0;

  /** Lifecycle fences owned by this facade instance. */
  private readonly readVersions = new Map<ChannelId, object>();
  private readonly historyVersions = new Map<ChannelId, object>();
  private cancelChannelListing: ((next?: Promise<void>) => void) | null = null;

  /** Channels we hold a live realtime subscription for → its teardown. */
  private readonly channelSubs = new Map<ChannelId, Unsubscribe>();

  /** Open watch() calls per channel. The Echo subscription stays until the last one releases. */
  private readonly channelWatchers = new Map<ChannelId, number>();
  private readonly lifecycleSubs: Unsubscribe[] = [];
  private userSubscription: Unsubscribe | null = null;
  private readonly hydrator: MessageHydrator;
  private detachHydrator: (() => void) | null = null;
  private readonly recovery: ChannelRecoveryController;

  constructor(options: ChatomChatOptions) {
    this.client = options.client;
    this.store = options.store ?? new ChatomStore(undefined, { maxMessagesPerChannel: options.maxMessagesPerChannel });
    this.transport = options.transport ?? new NullTransport();
    this.space = options.space;
    this.tenant = options.tenant;
    this.pageSize = options.pageSize ?? 50;
    this.generateId = options.generateId;
    this.channelNamer = options.channelNamer;
    this.eventHandlers = options.eventHandlers;
    this.actorType = options.actor?.type ?? options.actorType ?? "user";
    this.actor = options.actor
      ? { type: options.actor.type, id: options.actor.id }
      : options.userId !== undefined
        ? { type: this.actorType, id: options.userId }
        : undefined;
    this.backoff = new BackoffScheduler(options.backoff);

    if (options.onUnknownEvent) this.store.onUnknownEvent(options.onUnknownEvent);
    this.hydrator = new MessageHydrator(this.client, this.store, this.space);
    this.detachHydrator = this.hydrator.attach();

    const recoveryHost: RecoveryControllerHost = {
      client: this.client,
      store: this.store,
      hydrator: this.hydrator,
      space: this.space,
      pageSize: this.pageSize,
      onNotice: options.onNotice,
      eventHandlers: this.eventHandlers,
      isSubscribed: (channelId) => this.channelSubs.has(channelId),
      isActorTransitioning: () => this.actorTransitions > 0,
      getActorVersion: () => this.actorVersion,
      currentReadFence: (channelId) => this.currentReadFence(channelId),
      invalidateHistory: (channelId) => { this.historyVersions.delete(channelId); },
      onChannelCleared: (channelId) => {
        this.readVersions.delete(channelId);
        this.channelWatchers.delete(channelId);
        this.releaseChannelSubscription(channelId);
      },
    };
    this.recovery = new ChannelRecoveryController(recoveryHost);

    this.channels = {
      watch: () => this.watchChannels(),
      signal: () => this.store.selectChannels(),
    };
  }

  /** Set the typed acting actor; pending extension actions reject when the actor changes. Already-sent requests may still commit. */
  setActor(actor: ActorRef): void {
    if (this.actor?.type === actor.type && this.actor.id === actor.id) return;
    this.actorTransitions += 1;
    try {
      this.actorVersion += 1;
      this.stopChannelListing();
      this.historyVersions.clear();
      this.hydrator.cancelAll();
      this.recovery.resetForActorChange();
      invalidateExtensionActions(this.store);
      this.userSubscription?.();
      this.userSubscription = null;
      this.actorType = actor.type;
      this.actor = { type: actor.type, id: actor.id };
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

  /** Set the actor identifier keeping the current `actorType` (default `"user"`). */
  setUser(userId: UserId): void {
    this.setActor({ type: this.actorType, id: userId });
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
    this.stopChannelListing();
    this.readVersions.clear();
    this.historyVersions.clear();
    for (const unsub of this.channelSubs.values()) {
      unsub();
    }
    this.channelSubs.clear();
    this.channelWatchers.clear();
    this.userSubscription?.();
    this.userSubscription = null;
    this.recovery.resetAll();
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

  /** The acting typed actor, when configured. */
  get effectiveActor(): ActorRef | undefined {
    return this.actor;
  }

  /** @internal */
  get effectiveUserId(): UserId | undefined {
    return this.actor?.id;
  }

  /** @internal */
  get currentActorVersion(): number {
    return this.actorVersion;
  }

  /** @internal Lifecycle fence for an active channel watch or recovery read. */
  currentReadFence(channelId: ChannelId): () => boolean {
    const version = this.readVersions.get(channelId) ?? {};
    this.readVersions.set(channelId, version);
    return () => this.readVersions.get(channelId) === version;
  }

  /** @internal Fetch and merge one history page fenced against superseded reads or channel release. */
  async loadHistoryPage(channelId: ChannelId, cursor: string | null): Promise<boolean> {
    const isCurrentWatch = this.currentReadFence(channelId);
    const version = {};
    this.historyVersions.set(channelId, version);
    const isCurrent = () =>
      isCurrentWatch() && this.historyVersions.get(channelId) === version;

    const page = await this.client.messages.list(channelId, {
      limit: this.pageSize,
      ...(cursor !== null ? { cursor } : {}),
      ...(this.space !== undefined ? { space: this.space } : {}),
    });
    if (!isCurrent()) return false;
    this.store.upsertMessages(channelId, page.data);
    // Synchronous message listeners can release the watch or start another read.
    if (!isCurrent()) return false;
    const nextCursor = page.meta.next_cursor ?? null;
    this.store.setCursor(channelId, { nextCursor, hasMore: nextCursor !== null, loaded: true });
    return page.data.length > 0;
  }

  /** @internal Recover gaps detected after an action has left the realtime callback. */
  recoverActionGap(channelId: ChannelId, actorVersion: number): void {
    this.recovery.recoverActionGap(channelId, actorVersion);
  }

  /** @internal */
  get idFactory(): ClientMessageIdFactory | undefined {
    return this.generateId;
  }

  /** @internal */
  get customEventHandlers(): ChatomChatOptions["eventHandlers"] {
    return this.eventHandlers;
  }

  /** @internal */
  resolveChannelName(channelId: ChannelId): string {
    return this.channelNamer?.channel?.(channelId) ?? channelName(channelId, this.space, this.tenant);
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
        this.resolveChannelName(channelId),
        (event, payload) => {
          this.recovery.ingestEvent(channelId, event, payload);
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
      this.channelSubs.delete(channelId);
      const discardedRecovery = this.recovery.dropChannel(channelId);
      this.readVersions.delete(channelId);
      this.historyVersions.delete(channelId);
      unsub();
      if (discardedRecovery) this.store.requireRecovery(channelId);
    }
  }

  private stopChannelListing(): void {
    this.cancelChannelListing?.();
    this.cancelChannelListing = null;
  }

  private async watchChannels(): Promise<{
    channels: ReadableSignal<Channel[]>;
    unsubscribe: Unsubscribe;
  }> {
    // All consumers waiting on the same actor follow the newest reload, including its errors.
    const previous = this.cancelChannelListing;
    const current = new Promise<void>((resolve, reject) => {
      this.cancelChannelListing = resolve;
      const active = () => this.cancelChannelListing === resolve;
      void this.loadChannelPages(active).then(resolve, reject).finally(() => {
        if (active()) this.cancelChannelListing = null;
      });
    });
    previous?.(current);
    await current;
    return {
      channels: this.store.selectChannels(),
      unsubscribe: () => { /* No operation is required for this lifecycle callback. */ },
    };
  }

  private async loadChannelPages(active: () => boolean): Promise<void> {
    const seen = new Set<string>();
    let cursor: string | undefined;
    do {
      const page = await this.client.channels.list({
        ...(this.space !== undefined ? { space: this.space } : {}),
        ...(cursor !== undefined ? { cursor } : {}),
      });
      if (!active()) return;
      this.store.upsertChannels(page.data);
      cursor = page.meta.next_cursor ?? undefined;
      if (cursor !== undefined) {
        if (seen.has(cursor)) throw new Error("Channel pagination repeated a cursor.");
        seen.add(cursor);
      }
    } while (cursor !== undefined && active());
  }

  /** Viewer-scoped facts (including delete-for-self) arrive on the actor's private channel. */
  private subscribeUser(): void {
    if (this.userSubscription !== null || this.actor === undefined) return;
    const name = this.channelNamer?.user?.(this.actor) ?? userChannelName(this.actor, this.tenant);
    this.userSubscription = this.transport.subscribe(
      name,
      (event, payload) => {
        if (!isChatomEnvelope(payload) || payload.chatomspace !== (this.space ?? "default")) return;
        const data = payload.data;
        if (typeof data === "object" && data !== null && "channel_id" in data && typeof data.channel_id === "string") {
          const channelId = data.channel_id;
          if (!this.channelSubs.has(channelId)) return;
          this.recovery.ingestEvent(channelId, event, payload);
          return;
        }
        if (
          this.eventHandlers &&
          Object.hasOwn(this.eventHandlers, payload.type) &&
          this.store.acceptEvent(JSON.stringify([payload.source, payload.id]))
        ) {
          this.eventHandlers[payload.type]?.(payload, this.store);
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
    return this.recovery.recoverChannel(channelId);
  }
}

/** Convenience factory mirroring {@link createChatomClient}. */
export function createChatomChat(options: ChatomChatOptions): ChatomChat {
  return new ChatomChat(options);
}
