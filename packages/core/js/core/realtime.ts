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
  switch (event.type) {
    case "chatom.message.created": {
      const d = event.data;
      const doc = isMessageDocument(d.content) ? d.content : undefined;
      store.mergeMessageNotice(d.channel_id, {
        id: d.id,
        channel_id: d.channel_id,
        sender: d.sender,
        type: coerceMessageType(d.type),
        chatomorigin: event.chatomorigin,
        ...(event.chatomactor !== undefined ? { chatomactor: event.chatomactor } : {}),
        ...(d.body !== undefined ? { body: d.body } : {}),
        ...(doc !== undefined ? { content: doc } : {}),
        ...(d.client_message_id !== undefined ? { client_message_id: d.client_message_id } : {}),
        ...(event.chatomrevision !== undefined ? { revision: event.chatomrevision } : {}),
        ...(event.chatomposition !== undefined ? { position: event.chatomposition } : {}),
      });
      if (d.partial === true || (doc !== undefined && needsProjection(doc)) || (doc === undefined && !store.hasMessageContent(d.channel_id, d.id))) {
        store.requestMessageHydration(d.channel_id, d.id, event.chatomrevision);
      }
      return;
    }
    case "chatom.message.updated": {
      const d = event.data;
      const doc = isMessageDocument(d.content) ? d.content : undefined;
      store.applyMessageEdited({
        id: d.id,
        channel_id: d.channel_id,
        type: coerceMessageType(d.type),
        ...(Object.hasOwn(d, "body") ? { body: d.body ?? null } : {}),
        ...(doc !== undefined ? { content: doc } : {}),
        ...(Object.hasOwn(d, "edited_at") ? { edited_at: d.edited_at ?? null } : {}),
        ...(event.chatomrevision !== undefined ? { revision: event.chatomrevision } : {}),
      });
      if (d.partial === true || doc === undefined || needsProjection(doc)) {
        store.requestMessageHydration(d.channel_id, d.id, event.chatomrevision);
      }
      return;
    }
    case "chatom.message.deleted":
    case "chatom.message.hidden":
      store.removeMessage(
        event.data.channel_id,
        event.data.id,
        "scope" in event.data && event.data.scope === "self" ? undefined : event.chatomrevision,
      );
      return;
    case "chatom.message.restored":
    case "chatom.channel.created":
    case "chatom.channel.updated":
    case "chatom.channel.archived":
    case "chatom.message.pinned":
    case "chatom.message.unpinned":
    case "chatom.viewer.extension_state":
      store.requireRecovery(channelId);
      return;
    case "chatom.reaction.added":
      store.applyReactionAdded(event.data.channel_id, event.data.message_id, event.data.emoji);
      return;
    case "chatom.reaction.removed":
      store.applyReactionRemoved(event.data.channel_id, event.data.message_id, event.data.emoji);
      return;
    case "chatom.extension.updated": {
      const d = event.data;
      if (
        typeof d.idempotency_key === "string" &&
        skipExtensionActionEvent(store, event.chatomspace, {
          channelId: d.channel_id, messageId: d.message_id, instanceId: d.instance_id,
        }, d.idempotency_key, event.id)
      ) {
        return;
      }
      store.applyExtensionUpdated({
        channelId: d.channel_id,
        messageId: d.message_id,
        instanceId: d.instance_id,
        ...(typeof d.version === "number" ? { version: d.version } : {}),
        data: isRecord(d.data) ? d.data : {},
        type: d.type,
      });
      return;
    }
    case "chatom.member.added":
    case "chatom.member.role_changed":
      store.applyMemberAdded(event.data.channel_id, event.data.member, coerceRole(event.data.role));
      return;
    case "chatom.member.removed":
      store.applyMemberRemoved(event.data.channel_id, event.data.member);
      return;
    case "chatom.message.read":
    case "chatom.viewer.read":
      store.applyMessageRead(
        event.data.channel_id,
        event.data.reader,
        event.data.last_read_message_id ?? null,
        "unread_count" in event.data ? event.data.unread_count : undefined,
      );
      return;
    case "chatom.typing.started":
      onTyping(store, event.data.channel_id, event.data.actor, event.data.ttl_seconds);
      return;
    case "chatom.typing.stopped":
      onTyping(store, event.data.channel_id, event.data.actor);
      return;
    case "chatom.presence.changed":
      store.applyPresenceChange(channelId, actorKey(event.data.actor), event.data.online);
      return;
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

/** Extension renderers may need companion resources and viewer state absent from broadcast. */
function needsProjection(document: { content: unknown[] }): boolean {
  const pending: unknown[] = [...document.content];
  while (pending.length > 0) {
    const node = pending.pop();
    if (!isRecord(node)) continue;
    if (node.type === "extension") return true;
    if (Array.isArray(node.content)) pending.push(...(node.content as unknown[]));
  }
  return false;
}

const typingTimers = new WeakMap<ChatomStore, Map<string, ReturnType<typeof setTimeout>>>();

function onTyping(
  store: ChatomStore,
  channelId: ChannelId,
  actorRef: import("./types.js").ActorRef,
  ttlSeconds?: number,
): void {
  const actor = actorKey(actorRef);
  let timers = typingTimers.get(store);
  if (!timers) {
    timers = new Map();
    typingTimers.set(store, timers);
  }
  const timerKey = `${channelId}\0${actor}`;
  const pending = timers.get(timerKey);
  if (pending !== undefined) {
    clearTimeout(pending);
    timers.delete(timerKey);
  }
  if (ttlSeconds === undefined) {
    store.clearTyping(channelId, actor);
    return;
  }
  store.setTyping(channelId, actor);
  const ttl = Number.isFinite(ttlSeconds) && ttlSeconds > 0 ? ttlSeconds : 5;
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

const MESSAGE_TYPES = ["regular", "system", "ephemeral", "error", "deleted"] as const;
const ROLES = ["owner", "moderator", "member", "guest"] as const;

function coerceMessageType(value: string): (typeof MESSAGE_TYPES)[number] {
  return (MESSAGE_TYPES as readonly string[]).includes(value) ? (value as (typeof MESSAGE_TYPES)[number]) : "regular";
}

function coerceRole(value: string): (typeof ROLES)[number] {
  return (ROLES as readonly string[]).includes(value) ? (value as (typeof ROLES)[number]) : "member";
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
