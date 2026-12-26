/**
 * Realtime → store bridge.
 *
 * Subscribes a channel's broadcast events to {@link ChatomStore} mutations,
 * translating each wire event (verified against `packages/core/docs/broadcasting.md`
 * and the broadcasting package's operation stages) into the right
 * idempotent store call:
 *
 *   message.created  → reconcileMessage (dedup vs optimistic by client_message_id)
 *   message.updated  → applyMessageEdited
 *   message.deleted  → removeMessage
 *   message.hidden   → removeMessage (the stream withholds it; a moderator's view is refetched on demand)
 *   message.restored → requireRecovery (a fact of ids and status only: the message is read back)
 *   reaction.added   → applyReactionAdded
 *   reaction.removed → applyReactionRemoved
 *   extension.updated→ applyExtensionUpdated (skip matching echo keys)
 *   member.added     → applyMemberAdded
 *   member.removed   → applyMemberRemoved
 *   message.read     → applyMessageRead
 *   typing.started   → setTyping     (presence channel)
 *   typing.stopped   → clearTyping    (presence channel)
 *
 * Payloads are validated structurally (all wire values are stringified by the
 * core) and unknown events are recorded and malformed events are reported rather than thrown — realtime
 * is best-effort and a bad frame must never break the stream.
 */

import type { ChannelId, MessageDocument } from "./types.js";
import { actorKey, type ChatomStore } from "./store.js";
import { skipExtensionActionEvent } from "./extensionActions.js";
import {
  channelName,
  type ChatomTransport,
  type Unsubscribe,
} from "./transport.js";

import { KNOWN_EVENT_TYPES, type ChatomEvent, type UnknownChatomEvent } from "../generated/events.js";

/** Bind a channel and report malformed frames without interrupting the stream. */
export function bindChannelRealtime(
  store: ChatomStore,
  transport: ChatomTransport,
  channelId: ChannelId,
  onNotice?: (event: string, payload: unknown) => void,
  space?: string,
  tenant?: string,
): Unsubscribe {
  return transport.subscribe(channelName(channelId, space, tenant), (event, payload) => {
    applyEvent(store, channelId, event, payload, onNotice);
  });
}

/** Structural guard for the generated CE v1 contract (additive fields are allowed). */
export function isChatomEnvelope(value: unknown): value is UnknownChatomEvent {
  return isRecord(value) && value.specversion === "1.0" &&
    isNonEmptyString(value.id) && isNonEmptyString(value.type) &&
    isNonEmptyString(value.source) && isNonEmptyString(value.time) &&
    isNonEmptyString(value.dataschema) && value.datacontenttype === "application/json" &&
    isNonEmptyString(value.chatomspace) &&
    (value.chatomorigin === "human" || value.chatomorigin === "agent" || value.chatomorigin === "system") &&
    (value.chatomactor === undefined || isNonEmptyString(value.chatomactor)) &&
    (value.subject === undefined || isNonEmptyString(value.subject)) &&
    (value.chatomposition === undefined || isPosition(value.chatomposition)) &&
    (value.chatomrevision === undefined || isPosition(value.chatomrevision)) &&
    Object.hasOwn(value, "data");
}

/** Apply CE facts using their own type, irrespective of the transport label. */
export function applyEvent(
  store: ChatomStore,
  channelId: ChannelId,
  _event: string,
  envelope: unknown,
  onNotice?: (event: string, payload: unknown) => void,
  eventHandlers?: Record<string, (event: UnknownChatomEvent, store: ChatomStore) => void>,
): void {
  const malformed = () => {
    try { onNotice?.("malformed", envelope); } catch { /* Consumer diagnostics cannot break the stream. */ }
  };
  if (!isChatomEnvelope(envelope)) { malformed(); return; }
  const known = KNOWN_EVENT_TYPES.includes(envelope.type as ChatomEvent["type"]);
  if (known) {
    if (!isRecord(envelope.data) || !validKnownData(envelope.type as ChatomEvent["type"], envelope.data)) {
      malformed(); return;
    }
    if (isString(envelope.data.channel_id) && envelope.data.channel_id !== channelId) {
      malformed(); return;
    }
    if (!store.acceptEvent(JSON.stringify([envelope.source, envelope.id]))) return;
    if (envelope.chatomposition !== undefined) store.noteChannelPosition(channelId, envelope.chatomposition);
  }
  const event = envelope as ChatomEvent;
  const payload: Record<string, unknown> = {
    ...(isRecord(envelope.data) ? envelope.data : {}),
    ...(envelope.chatomrevision !== undefined ? { revision: envelope.chatomrevision } : {}),
    ...(envelope.chatomposition !== undefined ? { position: envelope.chatomposition } : {}),
    chatomorigin: envelope.chatomorigin,
    ...(envelope.chatomactor !== undefined ? { chatomactor: envelope.chatomactor } : {}),
  };
  switch (event.type) {
    case "chatom.message.created": onMessageCreated(store, payload); return;
    case "chatom.message.updated": onMessageUpdated(store, payload); return;
    case "chatom.message.deleted":
    case "chatom.message.hidden": onMessageDeleted(store, payload); return;
    case "chatom.message.restored": store.requireRecovery(channelId); return;
    case "chatom.reaction.added": onReaction(store, payload, "add"); return;
    case "chatom.reaction.removed": onReaction(store, payload, "remove"); return;
    case "chatom.extension.updated": onExtensionUpdated(store, payload, event.id, event.chatomspace); return;
    case "chatom.member.added":
    case "chatom.member.role_changed": onMemberAdded(store, payload); return;
    case "chatom.member.removed": onMemberRemoved(store, payload); return;
    case "chatom.message.read":
    case "chatom.viewer.read": onMessageRead(store, payload); return;
    case "chatom.typing.started": onTyping(store, payload, "start"); return;
    case "chatom.typing.stopped": onTyping(store, payload, "stop"); return;
    case "chatom.presence.changed": {
      const actor = event.data.actor;
      store.applyPresenceChange(channelId, actorKey(actor), event.data.online);
      return;
    }
    case "chatom.channel.created":
    case "chatom.channel.updated":
    case "chatom.channel.archived":
    case "chatom.message.pinned":
    case "chatom.message.unpinned":
    case "chatom.viewer.extension_state":
      // These thin facts lack the complete channel/viewer projection.
      store.requireRecovery(channelId); return;
    default: {
      const custom = eventHandlers && Object.hasOwn(eventHandlers, envelope.type)
        ? eventHandlers[envelope.type]
        : undefined;
      if (custom) {
        if (!store.acceptEvent(JSON.stringify([envelope.source, envelope.id]))) return;
        custom(envelope, store);
        return;
      }
      store.recordUnknownEvent(envelope);
      return;
    }
  }
}

function isPosition(value: unknown): value is number {
  return typeof value === "number" && Number.isSafeInteger(value) && value >= 0;
}
function isNonEmptyString(value: unknown): value is string { return isString(value) && value.length > 0; }
function optionalString(data: Record<string, unknown>, key: string): boolean {
  return data[key] === undefined || data[key] === null || isString(data[key]);
}
/** Optional hybrid-delivery fields: a document object and the budget-degradation flag. */
function validDelivery(d: Record<string, unknown>): boolean {
  return (d.content === undefined || isMessageDocument(d.content)) && (d.partial === undefined || typeof d.partial === "boolean");
}
function isMessageDocument(value: unknown): value is MessageDocument {
  return isRecord(value) && value.type === "doc" && Array.isArray(value.content);
}
function validKnownData(type: ChatomEvent["type"], d: Record<string, unknown>): boolean {
  switch (type) {
    case "chatom.message.created": return isString(d.id) && isString(d.channel_id) && isActorRef(d.sender) && isString(d.type) && optionalString(d, "body") && optionalString(d, "client_message_id") && validDelivery(d);
    case "chatom.message.updated": return isString(d.id) && isString(d.channel_id) && isString(d.type) && optionalString(d, "body") && optionalString(d, "edited_at") && validDelivery(d);
    case "chatom.message.deleted": return isString(d.id) && isString(d.channel_id) && isString(d.scope);
    case "chatom.message.hidden":
    case "chatom.message.restored": return isString(d.id) && isString(d.channel_id) && isString(d.status);
    case "chatom.reaction.added":
    case "chatom.reaction.removed": return isString(d.message_id) && isString(d.channel_id) && isString(d.emoji) && isActorRef(d.reactor);
    case "chatom.extension.updated": return isString(d.message_id) && isString(d.channel_id) && isString(d.instance_id) && isString(d.type) &&
      (d.data === undefined || isRecord(d.data)) && (d.version === undefined || isPosition(d.version)) && optionalString(d, "idempotency_key") && (d.actor === undefined || isActorRef(d.actor));
    case "chatom.member.added":
    case "chatom.member.role_changed": return isString(d.channel_id) && isActorRef(d.member) && isString(d.role);
    case "chatom.member.removed": return isString(d.channel_id) && isActorRef(d.member);
    case "chatom.message.read": return isString(d.channel_id) && isActorRef(d.reader) && optionalString(d, "last_read_message_id");
    case "chatom.viewer.read": return isString(d.channel_id) && isActorRef(d.reader) && optionalString(d, "last_read_message_id") && isPosition(d.unread_count);
    case "chatom.typing.started": return isString(d.channel_id) && isActorRef(d.actor) && isPosition(d.ttl_seconds);
    case "chatom.typing.stopped": return isString(d.channel_id) && isActorRef(d.actor);
    case "chatom.presence.changed": return isActorRef(d.actor) && typeof d.online === "boolean";
    case "chatom.channel.created":
    case "chatom.channel.updated":
    case "chatom.channel.archived": return isString(d.channel_id);
    case "chatom.message.pinned":
    case "chatom.message.unpinned": return isString(d.channel_id) && isString(d.message_id);
    case "chatom.viewer.extension_state": return isString(d.message_id) && isString(d.instance_id) && isRecord(d.viewer_state);
  }
}

function onMessageCreated(
  store: ChatomStore,
  payload: Record<string, unknown>,
): void {
  if (
    !isString(payload.id) ||
    !isString(payload.channel_id) ||
    !isActorRef(payload.sender) ||
    !isString(payload.type)
  ) {
    return;
  }
  const document = isMessageDocument(payload.content) ? payload.content : undefined;
  const revision = typeof payload.revision === "number" ? payload.revision : undefined;
  store.mergeMessageNotice(payload.channel_id, {
    id: payload.id,
    channel_id: payload.channel_id,
    sender: payload.sender,
    type: coerceMessageType(payload.type),
    ...(payload.chatomorigin === "human" || payload.chatomorigin === "agent" || payload.chatomorigin === "system" ? { chatomorigin: payload.chatomorigin } : {}),
    ...(isString(payload.chatomactor) ? { chatomactor: payload.chatomactor } : {}),
    ...(isString(payload.body) || payload.body === null ? { body: payload.body } : {}),
    ...(document !== undefined ? { content: document } : {}),
    ...(isString(payload.client_message_id) || payload.client_message_id === null
      ? { client_message_id: payload.client_message_id }
      : {}),
    ...(typeof payload.revision === "number"
      ? { revision: payload.revision }
      : {}),
    ...(typeof payload.position === "number"
      ? { position: payload.position }
      : {}),
  });
  // A degraded (`partial`) or document-less notice is completed from `GET /messages/{id}`,
  // unless the row already holds its document (for example from the send response).
  if (payload.partial === true || (document !== undefined && needsProjection(document)) || (document === undefined && !store.hasMessageContent(payload.channel_id, payload.id))) {
    store.requestMessageHydration(payload.channel_id, payload.id, revision);
  }
}

function onMessageUpdated(
  store: ChatomStore,
  payload: Record<string, unknown>,
): void {
  if (
    !isString(payload.id) ||
    !isString(payload.channel_id) ||
    !isString(payload.type)
  ) {
    return;
  }
  const document = isMessageDocument(payload.content) ? payload.content : undefined;
  const revision = typeof payload.revision === "number" ? payload.revision : undefined;
  store.applyMessageEdited({
    id: payload.id,
    channel_id: payload.channel_id,
    type: coerceMessageType(payload.type),
    ...(Object.hasOwn(payload, "body") ? { body: isString(payload.body) ? payload.body : null } : {}),
    ...(document !== undefined ? { content: document } : {}),
    ...(Object.hasOwn(payload, "edited_at")
      ? { edited_at: typeof payload.edited_at === "string" ? payload.edited_at : null }
      : {}),
    ...(revision !== undefined ? { revision } : {}),
  });
  // An edit changes the document, so a notice that lost it must be re-read.
  if (payload.partial === true || document === undefined || needsProjection(document)) {
    store.requestMessageHydration(payload.channel_id, payload.id, revision);
  }
}

/** Extension renderers may need companion resources and viewer state absent from broadcast. */
function needsProjection(document: { content: unknown[] }): boolean {
  const pending: unknown[] = [...document.content];
  while (pending.length > 0) {
    const node = pending.pop();
    if (!isRecord(node)) continue;
    if (node.type === "extension") return true;
    if (Array.isArray(node.content)) {
      const children: unknown[] = node.content;
      pending.push(...children);
    }
  }
  return false;
}

function onMessageDeleted(
  store: ChatomStore,
  payload: Record<string, unknown>,
): void {
  if (!isString(payload.id) || !isString(payload.channel_id)) {
    return;
  }
  store.removeMessage(
    payload.channel_id,
    payload.id,
    payload.scope !== "self" && typeof payload.revision === "number" ? payload.revision : undefined,
  );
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
  if (mode === "add") {
    store.applyReactionAdded(payload.channel_id, payload.message_id, payload.emoji);
  } else {
    store.applyReactionRemoved(payload.channel_id, payload.message_id, payload.emoji);
  }
}

function onExtensionUpdated(
  store: ChatomStore,
  payload: Record<string, unknown>,
  eventId: string,
  space: string,
): void {
  if (
    !isString(payload.message_id) ||
    !isString(payload.channel_id) ||
    !isString(payload.instance_id) ||
    (payload.data !== undefined && !isRecord(payload.data))
  ) {
    return;
  }

  // Matching keys and targets may be local echoes; actor identity is not known here.
  if (
    typeof payload.idempotency_key === "string" &&
    skipExtensionActionEvent(store, space, {
      channelId: payload.channel_id, messageId: payload.message_id, instanceId: payload.instance_id,
    }, payload.idempotency_key, eventId)
  ) {
    return;
  }

  store.applyExtensionUpdated({
    channelId: payload.channel_id,
    messageId: payload.message_id,
    instanceId: payload.instance_id,
    ...(typeof payload.version === "number" ? { version: payload.version } : {}),
    data: isRecord(payload.data) ? payload.data : {},
    ...(isString(payload.type) ? { type: payload.type } : {}),
  });
}

function onMemberAdded(
  store: ChatomStore,
  payload: Record<string, unknown>,
): void {
  if (
    !isString(payload.channel_id) ||
    !isActorRef(payload.member) ||
    !isString(payload.role)
  ) {
    return;
  }
  store.applyMemberAdded(payload.channel_id, payload.member, coerceRole(payload.role));
}

function onMemberRemoved(
  store: ChatomStore,
  payload: Record<string, unknown>,
): void {
  if (!isString(payload.channel_id) || !isActorRef(payload.member)) {
    return;
  }
  store.applyMemberRemoved(payload.channel_id, payload.member);
}

function onMessageRead(
  store: ChatomStore,
  payload: Record<string, unknown>,
): void {
  if (!isString(payload.channel_id) || !isActorRef(payload.reader)) {
    return;
  }
  store.applyMessageRead(
    payload.channel_id,
    payload.reader,
    typeof payload.last_read_message_id === "string" ? payload.last_read_message_id : null,
    typeof payload.unread_count === "number" ? payload.unread_count : undefined,
  );
}

const typingTimers = new WeakMap<ChatomStore, Map<string, ReturnType<typeof setTimeout>>>();

function onTyping(
  store: ChatomStore,
  payload: Record<string, unknown>,
  mode: "start" | "stop",
): void {
  if (!isString(payload.channel_id) || !isActorRef(payload.actor)) {
    return;
  }
  const channelId = payload.channel_id;
  const actor = actorKey(payload.actor);
  const timers = typingTimers.get(store) ?? new Map<string, ReturnType<typeof setTimeout>>();
  typingTimers.set(store, timers);
  const timerKey = `${channelId}\0${actor}`;
  const pending = timers.get(timerKey);
  if (pending !== undefined) {
    clearTimeout(pending);
    timers.delete(timerKey);
  }
  if (mode === "stop") {
    store.clearTyping(channelId, actor);
    return;
  }
  store.setTyping(channelId, actor);
  // The server does not broadcast typing.stopped when the key expires.
  const ttl = typeof payload.ttl_seconds === "number" && Number.isFinite(payload.ttl_seconds) && payload.ttl_seconds > 0
    ? payload.ttl_seconds
    : 5;
  const handle = setTimeout(() => {
    timers.delete(timerKey);
    store.clearTyping(channelId, actor);
  }, ttl * 1000);
  const serverTimer: unknown = handle;
  if (typeof serverTimer === "object" && serverTimer !== null && "unref" in serverTimer && typeof serverTimer.unref === "function") {
    (serverTimer as { unref: () => void }).unref();
  }
  timers.set(timerKey, handle);
}

// -- coercion / guards --------------------------------------------------------

const MESSAGE_TYPES = [
  "regular",
  "system",
  "ephemeral",
  "error",
  "deleted",
] as const;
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
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function isString(value: unknown): value is string {
  return typeof value === "string";
}

function isActorRef(value: unknown): value is import("./types.js").ActorRef {
  return isRecord(value) && isNonEmptyString(value.type) && isNonEmptyString(value.id);
}
