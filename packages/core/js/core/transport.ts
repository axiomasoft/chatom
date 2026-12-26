/**
 * Realtime transport for the reactive layer.
 *
 * The optional broadcasting package publishes operation facts over a swappable `BroadcastDriver` onto a
 * private Laravel channel named by the server's `ChannelNamer`: `chatom.channel.{channelId}` in the default space,
 * `chatom.space.{space}.channel.{channelId}` in any other. Typing fans out on the *presence*
 * channel of the same logical name. {@link channelName} and {@link userChannelName} mirror the default namer.
 *
 * A {@link ChatomTransport} only has to map a *logical* channel name to a real
 * subscription and pump `(event, payload)` pairs back. This package never bundles
 * `laravel-echo` / `pusher-js` / `reverb`: {@link LaravelEchoTransport} accepts an
 * already-constructed Echo instance (peer/optional), so the consumer owns the
 * socket stack. {@link NullTransport} and {@link FakeTransport} cover the
 * "no realtime" mode and tests.
 */

import type { ActorRef, ChannelId } from "./types.js";
import { KNOWN_EVENT_TYPES } from "../generated/events.js";

/** Connection lifecycle as the reactive layer sees it. */
export type ConnectionState = "connecting" | "open" | "closed";

/** A realtime event handler: raw broadcast event name + its JSON payload. */
export type TransportEventHandler = (event: string, payload: unknown) => void;

/** Tear down a subscription. Idempotent — calling twice is a no-op. */
export type Unsubscribe = () => void;

/**
 * The transport contract the reactive layer depends on. Implementations map a
 * logical channel name (`chatom.channel.{id}` / its presence twin) to a concrete
 * subscription and forward every event into `onEvent`.
 */
export interface ChatomTransport {
  /**
   * Subscribe to a logical broadcast channel. `onEvent` receives the *bare* event
   * name (`message.created`, not `.message.created`) and the raw payload.
   * Returns an {@link Unsubscribe}.
   */
  subscribe(channel: string, onEvent: TransportEventHandler): Unsubscribe;
  /** Open the underlying connection (idempotent). */
  connect(): void;
  /** Close the underlying connection and drop all subscriptions. */
  disconnect(): void;
  /** Current connection state. */
  state(): ConnectionState;
  /** Observe connection-state transitions. Returns an unsubscribe. */
  onStateChange(handler: (state: ConnectionState) => void): Unsubscribe;
  /**
   * Observe successful reconnects (a transition back to `open` after a drop).
   * The reactive layer uses this to reconcile history missed during the gap.
   */
  onReconnect(handler: () => void): Unsubscribe;
}

const DEFAULT_SPACE = "default";
const SAFE_SEGMENT = /^[A-Za-z0-9_:@-]+$/;

/**
 * One channel-name segment as the server's default namer writes it: as is when it matches `^[A-Za-z0-9_:@-]+$`,
 * otherwise `~` + unpadded base64url of its UTF-8 bytes (Laravel matches a channel `{param}` as `[^.]+`).
 */
export function channelSegment(value: string): string {
  if (SAFE_SEGMENT.test(value)) {
    return value;
  }
  let binary = "";
  for (const byte of new TextEncoder().encode(value)) {
    binary += String.fromCharCode(byte);
  }
  return "~" + btoa(binary).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
}

/** `chatom.tenant.{tenant}.` inside a tenant, nothing outside one (the server namer's tenant prefix). */
function tenantPrefix(tenant?: string): string {
  return tenant === undefined ? "" : `chatom.tenant.${channelSegment(tenant)}.`;
}

/**
 * The private channel a chatom channel's events fan out on (and its presence twin's name). The default space, or
 * no space, keeps `chatom.channel.{channelId}`; another space publishes on `chatom.space.{space}.channel.{channelId}`.
 * Inside a tenant the name starts with `chatom.tenant.{tenant}.`.
 */
export function channelName(channelId: ChannelId, space?: string, tenant?: string): string {
  if (space === undefined || space === DEFAULT_SPACE) {
    return `${tenantPrefix(tenant)}chatom.channel.${channelSegment(channelId)}`;
  }
  return `${tenantPrefix(tenant)}chatom.space.${channelSegment(space)}.channel.${channelSegment(channelId)}`;
}

/** The per-actor private channel (`toUser`): `chatom.user.{type}:{id}`, inside a tenant prefixed like {@link channelName}. */
export function userChannelName(actor: ActorRef, tenant?: string): string {
  return `${tenantPrefix(tenant)}chatom.user.${channelSegment(`${actor.type}:${actor.id}`)}`;
}

// ---------------------------------------------------------------------------
// State machine shared by the bundled transports
// ---------------------------------------------------------------------------

/**
 * Small reusable connection-state holder: tracks the current state, notifies
 * `onStateChange` subscribers, and fires `onReconnect` whenever it transitions
 * to `open` *after* having been `open` at least once before.
 */
class ConnectionStateMachine {
  private current: ConnectionState = "closed";
  private hasConnectedBefore = false;
  private readonly stateHandlers = new Set<(s: ConnectionState) => void>();
  private readonly reconnectHandlers = new Set<() => void>();

  get(): ConnectionState {
    return this.current;
  }

  set(next: ConnectionState): void {
    if (next === this.current) {
      return;
    }

    const wasReconnect = next === "open" && this.hasConnectedBefore;
    if (next === "open") {
      this.hasConnectedBefore = true;
    }

    this.current = next;
    for (const handler of this.stateHandlers) {
      handler(next);
    }
    if (wasReconnect) {
      for (const handler of this.reconnectHandlers) {
        handler();
      }
    }
  }

  onStateChange(handler: (s: ConnectionState) => void): Unsubscribe {
    this.stateHandlers.add(handler);
    return () => {
      this.stateHandlers.delete(handler);
    };
  }

  onReconnect(handler: () => void): Unsubscribe {
    this.reconnectHandlers.add(handler);
    return () => {
      this.reconnectHandlers.delete(handler);
    };
  }
}

// ---------------------------------------------------------------------------
// NullTransport — the "no realtime" mode
// ---------------------------------------------------------------------------

/**
 * A transport that never connects and never delivers events. Use it when a
 * consumer wants the store + REST + optimistic flow without a socket layer (the
 * core's `null` broadcast driver has the same shape on the server side).
 */
export class NullTransport implements ChatomTransport {
  private readonly machine = new ConnectionStateMachine();

  subscribe(): Unsubscribe {
    return () => { /* No operation is required for this lifecycle callback. */ };
  }

  connect(): void {
    this.machine.set("open");
  }

  disconnect(): void {
    this.machine.set("closed");
  }

  state(): ConnectionState {
    return this.machine.get();
  }

  onStateChange(handler: (state: ConnectionState) => void): Unsubscribe {
    return this.machine.onStateChange(handler);
  }

  onReconnect(handler: () => void): Unsubscribe {
    return this.machine.onReconnect(handler);
  }
}

// ---------------------------------------------------------------------------
// FakeTransport — drive events by hand in tests
// ---------------------------------------------------------------------------

/**
 * An in-memory transport for tests. Push events with {@link emit}, simulate a
 * connection drop + recovery with {@link drop} / {@link restore}, and assert on
 * the channels that were subscribed.
 */
export class FakeTransport implements ChatomTransport {
  private readonly machine = new ConnectionStateMachine();
  private readonly handlers = new Map<string, Set<TransportEventHandler>>();

  subscribe(channel: string, onEvent: TransportEventHandler): Unsubscribe {
    let set = this.handlers.get(channel);
    if (!set) {
      set = new Set();
      this.handlers.set(channel, set);
    }
    set.add(onEvent);
    return () => {
      const current = this.handlers.get(channel);
      current?.delete(onEvent);
      if (current?.size === 0) {
        this.handlers.delete(channel);
      }
    };
  }

  connect(): void {
    this.machine.set("open");
  }

  disconnect(): void {
    this.machine.set("closed");
  }

  state(): ConnectionState {
    return this.machine.get();
  }

  onStateChange(handler: (state: ConnectionState) => void): Unsubscribe {
    return this.machine.onStateChange(handler);
  }

  onReconnect(handler: () => void): Unsubscribe {
    return this.machine.onReconnect(handler);
  }

  /** Deliver an event to every handler currently subscribed to `channel`. */
  emit(channel: string, event: string, payload: unknown): void {
    const set = this.handlers.get(channel);
    if (!set) {
      return;
    }
    for (const handler of [...set]) {
      handler(event, payload);
    }
  }

  /** Simulate a connection drop (state → `closed`). */
  drop(): void {
    this.machine.set("closed");
  }

  /**
   * Simulate recovery (state → `open`), firing `onReconnect` if it had been
   * `open` before. Subscriptions are preserved across a drop/restore — Echo
   * resubscribes its channels on reconnect, and so do we.
   */
  restore(): void {
    this.machine.set("connecting");
    this.machine.set("open");
  }

  /** True if anything is currently subscribed to `channel`. */
  hasSubscription(channel: string): boolean {
    return (this.handlers.get(channel)?.size ?? 0) > 0;
  }
}

// ---------------------------------------------------------------------------
// LaravelEchoTransport — adapter over a consumer-provided Echo instance
// ---------------------------------------------------------------------------

/**
 * The minimal slice of a `laravel-echo` channel we use. Both private and
 * presence channels expose `listen`; we deliberately keep the surface tiny so we
 * never have to depend on the `laravel-echo` types at build time.
 */
export interface EchoChannelLike {
  listen(event: string, callback: (payload: unknown) => void): EchoChannelLike;
  stopListening?(event: string): EchoChannelLike;
  listenToAll?(callback: TransportEventHandler): EchoChannelLike;
}

/** The minimal slice of a `laravel-echo` connector we touch for state. */
export interface EchoConnectorLike {
  socket?: {
    on(event: string, callback: (...args: unknown[]) => void): void;
  };
}

/**
 * The minimal `laravel-echo` instance shape this adapter needs. A real
 * `Echo` from `laravel-echo` is structurally assignable to this — we only ever
 * call `private()`, `join()` when the connector has it, `leaveChannel()` and
 * `disconnect()`, and optionally read the Pusher/Reverb connector to observe
 * socket state. `leaveChannel` takes the name Echo stored: `private-` / `presence-`
 * plus the logical name. The bare name is not a key in the connector.
 */
export interface EchoLike {
  private(channel: string): EchoChannelLike;
  /** Presence channel for the same logical name. Absent on a private-only double. */
  join?(channel: string): EchoChannelLike;
  leaveChannel(channel: string): void;
  disconnect?(): void;
  connector?: {
    pusher?: {
      connection?: {
        bind(event: string, callback: (...args: unknown[]) => void): void;
      };
    };
  };
}

/** Normalize Echo's leading dot and optional application namespace. */
export function normalizeEventName(event: string): string {
  const bare = event.replace(/^\./, "").replace(/\\/g, ".");
  const start = bare.indexOf("chatom.");
  return start >= 0 ? bare.slice(start) : bare;
}

/** Options for {@link LaravelEchoTransport}. */
export interface LaravelEchoTransportOptions {
  /**
   * Explicit list of bare event names to listen for on each channel. Defaults to
   * the full set of `chatom.channel.{id}` mutation events. Override only to
   * narrow the surface.
   */
  events?: readonly string[];
  /**
   * Predicate deciding whether a logical channel name has a companion presence
   * channel to join (defaults to `/\.channel\.[^.]+$/`).
   */
  presenceMatcher?: (channelName: string) => boolean;
}

/**
 * Adapter that binds a consumer-provided `laravel-echo` instance to the
 * {@link ChatomTransport} contract.
 *
 * It subscribes to the *private* `chatom.channel.{id}` channel and, when the Echo
 * instance can `join`, to the presence channel of the same logical name. Typing
 * and online presence are published only on that presence channel. Listeners use
 * the leading-dot form Echo expects for raw broadcast names (`.message.created`)
 * and normalise back to the bare name before handing the payload to the reactive
 * layer. The Echo instance is never created here — the consumer wires up
 * Reverb/Pusher/Ably and channel authorization itself.
 */
const PRESENCE_EVENTS = [
  "chatom.typing.started",
  "chatom.typing.stopped",
  "chatom.presence.changed",
] as const;

export class LaravelEchoTransport implements ChatomTransport {
  private readonly machine = new ConnectionStateMachine();
  private readonly events: readonly string[] | undefined;
  private readonly presenceMatcher: (channelName: string) => boolean;
  /** Active subscriptions keyed by channel name → set of fan-out handlers. */
  private readonly channels = new Map<string, Set<TransportEventHandler>>();
  /** Logical names whose presence channel was joined. */
  private readonly presence = new Set<string>();

  constructor(
    private readonly echo: EchoLike,
    options: LaravelEchoTransportOptions = {},
  ) {
    this.events = options.events;
    this.presenceMatcher = options.presenceMatcher ?? ((name) => /\.channel\.[^.]+$/.test(name));
    this.bindSocketState();
  }

  subscribe(channel: string, onEvent: TransportEventHandler): Unsubscribe {
    const existing = this.channels.get(channel);
    if (existing) {
      existing.add(onEvent);
      return () => { this.removeHandler(channel, onEvent); };
    }

    const handlers = new Set<TransportEventHandler>([onEvent]);
    this.channels.set(channel, handlers);

    const echoChannel = this.echo.private(channel);
    const forward: TransportEventHandler = (event, payload) => {
      for (const handler of [...handlers]) {
        handler(normalizeEventName(event), payload);
      }
    };
    if (this.events === undefined && typeof echoChannel.listenToAll === "function") {
      echoChannel.listenToAll(forward);
    } else {
      for (const event of this.events ?? KNOWN_EVENT_TYPES) {
        echoChannel.listen(`.${event}`, (payload: unknown) => { forward(event, payload); });
      }
    }
    if (this.joinPresence(channel, forward)) {
      this.presence.add(channel);
    }

    return () => { this.removeHandler(channel, onEvent); };
  }

  connect(): void {
    // Echo connects eagerly; surface "open" so dependents start reconciling.
    if (this.machine.get() !== "open") {
      this.machine.set("open");
    }
  }

  disconnect(): void {
    for (const channel of this.channels.keys()) {
      this.leaveEcho(channel);
    }
    this.channels.clear();
    this.presence.clear();
    this.echo.disconnect?.();
    this.machine.set("closed");
  }

  state(): ConnectionState {
    return this.machine.get();
  }

  onStateChange(handler: (state: ConnectionState) => void): Unsubscribe {
    return this.machine.onStateChange(handler);
  }

  onReconnect(handler: () => void): Unsubscribe {
    return this.machine.onReconnect(handler);
  }

  private removeHandler(channel: string, onEvent: TransportEventHandler): void {
    const handlers = this.channels.get(channel);
    if (!handlers) {
      return;
    }
    handlers.delete(onEvent);
    if (handlers.size === 0) {
      this.channels.delete(channel);
      this.leaveEcho(channel);
    }
  }

  /**
   * Typing and presence are not on the private channel. Join fails closed: a
   * presence-auth error leaves the private subscription in place.
   */
  private joinPresence(channel: string, forward: TransportEventHandler): boolean {
    if (!this.presenceMatcher(channel)) return false;
    const events = (this.events ?? PRESENCE_EVENTS).filter((event) =>
      (PRESENCE_EVENTS as readonly string[]).includes(event),
    );
    if (events.length === 0 || typeof this.echo.join !== "function") {
      return false;
    }
    try {
      const presence = this.echo.join(channel);
      for (const event of events) {
        presence.listen(`.${event}`, (payload: unknown) => { forward(event, payload); });
      }
      return true;
    } catch {
      return false;
    }
  }

  /** Echo keys sockets as `private-${name}` and `presence-${name}`, not the bare name. */
  private leaveEcho(channel: string): void {
    this.echo.leaveChannel(`private-${channel}`);
    if (this.presence.delete(channel)) {
      this.echo.leaveChannel(`presence-${channel}`);
    }
  }

  /**
   * Mirror the Pusher/Reverb socket lifecycle into our state machine when the
   * connector is reachable. When it isn't (custom connectors), `connect()` still
   * drives the state, so reconnect reconciliation degrades gracefully.
   */
  private bindSocketState(): void {
    const connection = this.echo.connector?.pusher?.connection;
    if (!connection) {
      return;
    }

    connection.bind("connecting", () => { this.machine.set("connecting"); });
    connection.bind("connected", () => { this.machine.set("open"); });
    connection.bind("unavailable", () => { this.machine.set("closed"); });
    connection.bind("disconnected", () => { this.machine.set("closed"); });
    connection.bind("failed", () => { this.machine.set("closed"); });
  }
}
