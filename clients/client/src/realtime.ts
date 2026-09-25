/**
 * Realtime → store bridge (U2, plan §3.1 + §5).
 *
 * Subscribes a channel's broadcast events to {@link ChatomStore} mutations,
 * translating each core event (verified against `docs/realtime/broadcasting.md`
 * and `BroadcastDomainEvents.php` / `BroadcastMessage.php`) into the right
 * idempotent store call:
 *
 *   message.created  → reconcileMessage (dedup vs optimistic by client_message_id)
 *   message.updated  → applyMessageEdited
 *   message.deleted  → removeMessage
 *   reaction.added   → applyReactionAdded
 *   reaction.removed → applyReactionRemoved
 *   extension.updated→ applyExtensionUpdated (skip own actor-tagged echo)
 *   member.added     → applyMemberAdded
 *   member.removed   → applyMemberRemoved
 *   message.read     → applyMessageRead
 *   typing.started   → setTyping     (presence channel)
 *   typing.stopped   → clearTyping    (presence channel)
 *
 * Payloads are validated structurally (all wire values are stringified by the
 * core) and unknown/malformed events are dropped rather than thrown — realtime
 * is best-effort and a bad frame must never break the stream.
 */

import type { ChannelId } from "./types.js";
import type { ChatomStore } from "./store.js";
import {
  channelName,
  type ChatomTransport,
  type Unsubscribe,
} from "./transport.js";

/** Wire shape of `message.created`. */
interface MessageCreatedPayload {
  id: string;
  channel_id: string;
  sender_id: string;
  type: string;
  body: string | null;
  /** Present when echoing back a client's optimistic send. */
  client_message_id?: string | null;
}

/** Wire shape of `message.updated`. */
interface MessageUpdatedPayload {
  id: string;
  channel_id: string;
  type: string;
  body: string | null;
  edited_at: string | null;
}

/** Wire shape of `message.deleted`. */
interface MessageDeletedPayload {
  id: string;
  channel_id: string;
  scope: string;
}

/** Wire shape of `reaction.added` / `reaction.removed`. */
interface ReactionPayload {
  message_id: string;
  channel_id: string;
  emoji: string;
  user_id: string;
}

/**
 * Wire shape of `extension.updated` (Slice 6a). `data` is the AGGREGATE instance
 * state (not a per-viewer bool). It is ACTOR-TAGGED (`actor_id`) and carries the
 * action's `idempotency_key` so the optimistic actor can skip its OWN echo while
 * applying every OTHER actor's update.
 */
interface ExtensionUpdatedPayload {
  message_id: string;
  channel_id: string;
  instance_id: string;
  type: string;
  version: number;
  data: Record<string, unknown>;
  actor_id?: string | null;
  idempotency_key?: string | null;
}

/** Wire shape of `member.added`. */
interface MemberAddedPayload {
  channel_id: string;
  user_id: string;
  role: string;
}

/** Wire shape of `member.removed`. */
interface MemberRemovedPayload {
  channel_id: string;
  user_id: string;
}

/** Wire shape of `message.read`. */
interface MessageReadPayload {
  channel_id: string;
  reader_id: string;
  last_read_message_id: string | null;
}

/** Wire shape of `typing.started` / `typing.stopped` (presence). */
interface TypingPayload {
  channel_id: string;
  user_id: string;
}

/**
 * Bind a single channel's broadcast events to the store. Returns an
 * {@link Unsubscribe} that drops the transport subscription. The same logical
 * channel carries both the private mutation events and (when the transport
 * exposes a presence channel under the same name) the typing events.
 */
export function bindChannelRealtime(
  store: ChatomStore,
  transport: ChatomTransport,
  channelId: ChannelId,
  onNotice?: (event: string, payload: unknown) => void,
): Unsubscribe {
  return transport.subscribe(channelName(channelId), (event, payload) => {
    if (onNotice) {
      onNotice(event, payload);
    } else {
      applyEvent(store, channelId, event, payload);
    }
  });
}

/**
 * Apply a single broadcast event to the store. Exported for the chat facade and
 * tests; safe to call with any `event`/`payload` — unknown shapes are ignored.
 */
export function applyEvent(
  store: ChatomStore,
  channelId: ChannelId,
  event: string,
  payload: unknown,
): void {
  if (!isRecord(payload)) {
    return;
  }

  const wire = unwrapEnvelope(payload);
  if (wire.eventId !== undefined && !store.acceptEvent(wire.eventId)) {
    return;
  }
  if (wire.channelPosition !== undefined) {
    store.noteChannelPosition(channelId, wire.channelPosition);
  }
  if (wire.resourceRevision !== undefined) {
    payload = { ...wire.data, revision: wire.resourceRevision };
  } else {
    payload = wire.data;
  }
  if (!isRecord(payload)) {
    return;
  }

  switch (event) {
    case "message.created":
      onMessageCreated(store, payload);
      return;
    case "message.updated":
      onMessageUpdated(store, payload);
      return;
    case "message.deleted":
      onMessageDeleted(store, payload);
      return;
    case "reaction.added":
      onReaction(store, payload, "add");
      return;
    case "reaction.removed":
      onReaction(store, payload, "remove");
      return;
    case "extension.updated":
      onExtensionUpdated(store, payload);
      return;
    case "member.added":
      onMemberAdded(store, payload);
      return;
    case "member.removed":
      onMemberRemoved(store, payload);
      return;
    case "message.read":
      onMessageRead(store, payload);
      return;
    case "typing.started":
      onTyping(store, payload, "start");
      return;
    case "typing.stopped":
      onTyping(store, payload, "stop");
      return;
    default:
      // Unknown event — ignore (forward-compatible with new core events).
      return;
  }
}

function onMessageCreated(store: ChatomStore, payload: Record<string, unknown>): void {
  if (
    !isString(payload.id) ||
    !isString(payload.channel_id) ||
    !isString(payload.sender_id) ||
    !isString(payload.type)
  ) {
    return;
  }
  const p = payload as unknown as MessageCreatedPayload;
  store.mergeMessageNotice(p.channel_id, {
    id: p.id,
    channel_id: p.channel_id,
    sender_id: p.sender_id,
    type: coerceMessageType(p.type),
    ...(p.body !== undefined ? { body: p.body } : {}),
    ...(p.client_message_id !== undefined ? { client_message_id: p.client_message_id } : {}),
    ...(typeof payload.revision === "number" ? { revision: payload.revision } : {}),
  });
}

function unwrapEnvelope(payload: Record<string, unknown>): {
  data: Record<string, unknown>;
  eventId?: string;
  resourceRevision?: number;
  channelPosition?: number;
} {
  if (isString(payload.event) && isRecord(payload.data) && isString(payload.event_id)) {
    return {
      data: payload.data,
      eventId: payload.event_id,
      ...(typeof payload.resource_revision === "number"
        ? { resourceRevision: payload.resource_revision }
        : {}),
      ...(typeof payload.channel_position === "number"
        ? { channelPosition: payload.channel_position }
        : {}),
    };
  }
  return { data: payload };
}

function onMessageUpdated(store: ChatomStore, payload: Record<string, unknown>): void {
  if (!isString(payload.id) || !isString(payload.channel_id) || !isString(payload.type)) {
    return;
  }
  const p = payload as unknown as MessageUpdatedPayload;
  store.applyMessageEdited({
    id: p.id,
    channel_id: p.channel_id,
    type: coerceMessageType(p.type),
    ...(Object.hasOwn(payload, "body") ? { body: p.body ?? null } : {}),
    ...(Object.hasOwn(payload, "edited_at")
      ? { edited_at: typeof p.edited_at === "string" ? p.edited_at : null }
      : {}),
    ...(typeof payload.revision === "number" ? { revision: payload.revision } : {}),
  });
}

function onMessageDeleted(store: ChatomStore, payload: Record<string, unknown>): void {
  if (!isString(payload.id) || !isString(payload.channel_id)) {
    return;
  }
  const p = payload as unknown as MessageDeletedPayload;
  store.removeMessage(p.channel_id, p.id, typeof payload.revision === "number" ? payload.revision : undefined);
}

function onReaction(
  store: ChatomStore,
  payload: Record<string, unknown>,
  mode: "add" | "remove",
): void {
  if (
    !isString(payload.message_id) ||
    !isString(payload.channel_id) ||
    !isString(payload.emoji)
  ) {
    return;
  }
  const p = payload as unknown as ReactionPayload;
  if (mode === "add") {
    store.applyReactionAdded(p.channel_id, p.message_id, p.emoji);
  } else {
    store.applyReactionRemoved(p.channel_id, p.message_id, p.emoji);
  }
}

function onExtensionUpdated(
  store: ChatomStore,
  payload: Record<string, unknown>,
): void {
  if (
    !isString(payload.message_id) ||
    !isString(payload.channel_id) ||
    !isString(payload.instance_id) ||
    !isRecord(payload.data)
  ) {
    return;
  }
  const p = payload as unknown as ExtensionUpdatedPayload;

  // Own-echo dedup: the optimistic actor already reflects this action (optimistic
  // apply + REST projected-state reconcile), so skip its OWN actor-tagged echo —
  // identified by the action's idempotency_key. Every OTHER actor's update (a
  // different key, or no key) is applied so the aggregate stays live.
  if (
    typeof p.idempotency_key === "string" &&
    store.isOwnExtensionAction(p.idempotency_key)
  ) {
    return;
  }

  store.applyExtensionUpdated({
    channelId: p.channel_id,
    messageId: p.message_id,
    instanceId: p.instance_id,
    version: typeof p.version === "number" ? p.version : 0,
    data: p.data,
    ...(isString(p.type) ? { type: p.type } : {}),
  });
}

function onMemberAdded(store: ChatomStore, payload: Record<string, unknown>): void {
  if (!isString(payload.channel_id) || !isString(payload.user_id) || !isString(payload.role)) {
    return;
  }
  const p = payload as unknown as MemberAddedPayload;
  store.applyMemberAdded(p.channel_id, p.user_id, coerceRole(p.role));
}

function onMemberRemoved(store: ChatomStore, payload: Record<string, unknown>): void {
  if (!isString(payload.channel_id) || !isString(payload.user_id)) {
    return;
  }
  const p = payload as unknown as MemberRemovedPayload;
  store.applyMemberRemoved(p.channel_id, p.user_id);
}

function onMessageRead(store: ChatomStore, payload: Record<string, unknown>): void {
  if (!isString(payload.channel_id) || !isString(payload.reader_id)) {
    return;
  }
  const p = payload as unknown as MessageReadPayload;
  store.applyMessageRead(
    p.channel_id,
    p.reader_id,
    typeof p.last_read_message_id === "string" ? p.last_read_message_id : null,
  );
}

function onTyping(
  store: ChatomStore,
  payload: Record<string, unknown>,
  mode: "start" | "stop",
): void {
  if (!isString(payload.channel_id) || !isString(payload.user_id)) {
    return;
  }
  const p = payload as unknown as TypingPayload;
  if (mode === "start") {
    store.setTyping(p.channel_id, p.user_id);
  } else {
    store.clearTyping(p.channel_id, p.user_id);
  }
}

// -- coercion / guards --------------------------------------------------------

const MESSAGE_TYPES = ["regular", "system", "ephemeral", "error", "deleted"] as const;
const ROLES = ["owner", "moderator", "member", "guest"] as const;

function coerceMessageType(value: string): (typeof MESSAGE_TYPES)[number] {
  return (MESSAGE_TYPES as readonly string[]).includes(value)
    ? (value as (typeof MESSAGE_TYPES)[number])
    : "regular";
}

function coerceRole(value: string): (typeof ROLES)[number] {
  return (ROLES as readonly string[]).includes(value)
    ? (value as (typeof ROLES)[number])
    : "member";
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null;
}

function isString(value: unknown): value is string {
  return typeof value === "string";
}
