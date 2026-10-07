/**
 * Realtime → store bridge (U2, plan §3.1 + §5).
 *
 * Subscribes a channel's broadcast events to {@link ChatomStore} mutations,
 * translating each wire event (verified against `docs/realtime/broadcasting.md`
 * and the broadcasting package's operation stages) into the right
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
 * core) and unknown events are recorded and malformed events are reported rather than thrown — realtime
 * is best-effort and a bad frame must never break the stream.
 */

import type { ChannelId } from "./types.js";
import { actorKey, type ChatomStore } from "./store.js";
import {
  channelName,
  type ChatomTransport,
  type Unsubscribe,
} from "./transport.js";

import { KNOWN_EVENT_TYPES, type ChatomEvent, type UnknownChatomEvent } from "../generated/events.js";

import type {
  MessageCreatedData as MessageCreatedPayload,
  MessageUpdatedData as MessageUpdatedPayload,
  MessageDeletedData as MessageDeletedPayload,
  ReactionAddedData as ReactionPayload,
  ExtensionUpdatedData as ExtensionUpdatedPayload,
  MemberAddedData as MemberAddedPayload,
  MemberRemovedData as MemberRemovedPayload,
  MessageReadData as MessageReadPayload,
  TypingStartedData as TypingPayload,
} from "../generated/events.js";

/** Bind a channel and report malformed frames without interrupting the stream. */
export function bindChannelRealtime(
  store: ChatomStore,
  transport: ChatomTransport,
  channelId: ChannelId,
  onNotice?: (event: string, payload: unknown) => void,
): Unsubscribe {
  return transport.subscribe(channelName(channelId), (event, payload) => {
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
    case "chatom.message.deleted": onMessageDeleted(store, payload); return;
    case "chatom.reaction.added": onReaction(store, payload, "add"); return;
    case "chatom.reaction.removed": onReaction(store, payload, "remove"); return;
    case "chatom.extension.updated": onExtensionUpdated(store, payload); return;
    case "chatom.member.added":
    case "chatom.member.role_changed": onMemberAdded(store, payload); return;
    case "chatom.member.removed": onMemberRemoved(store, payload); return;
    case "chatom.message.read":
    case "chatom.viewer.read": onMessageRead(store, payload); return;
    case "chatom.typing.started": onTyping(store, payload, "start"); return;
    case "chatom.typing.stopped": onTyping(store, payload, "stop"); return;
    case "chatom.presence.changed": {
      const actor = event.data.actor;
      const current = store.presence(channelId).filter((key) => key !== actorKey(actor));
      store.setPresence(channelId, event.data.online ? [...current, actorKey(actor)] : current);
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
    default: store.recordUnknownEvent(envelope); return;
  }
}

function isPosition(value: unknown): value is number {
  return typeof value === "number" && Number.isSafeInteger(value) && value >= 0;
}
function isNonEmptyString(value: unknown): value is string { return isString(value) && value.length > 0; }
function optionalString(data: Record<string, unknown>, key: string): boolean {
  return data[key] === undefined || data[key] === null || isString(data[key]);
}
function validKnownData(type: ChatomEvent["type"], d: Record<string, unknown>): boolean {
  switch (type) {
    case "chatom.message.created": return isString(d.id) && isString(d.channel_id) && isActorRef(d.sender) && isString(d.type) && optionalString(d, "body") && optionalString(d, "client_message_id");
    case "chatom.message.updated": return isString(d.id) && isString(d.channel_id) && isString(d.type) && optionalString(d, "body") && optionalString(d, "edited_at");
    case "chatom.message.deleted": return isString(d.id) && isString(d.channel_id) && isString(d.scope);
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
  const p = payload as unknown as MessageCreatedPayload;
  store.mergeMessageNotice(p.channel_id, {
    id: p.id,
    channel_id: p.channel_id,
    sender: p.sender,
    type: coerceMessageType(p.type),
    ...(payload.chatomorigin === "human" || payload.chatomorigin === "agent" || payload.chatomorigin === "system" ? { chatomorigin: payload.chatomorigin } : {}),
    ...(isString(payload.chatomactor) ? { chatomactor: payload.chatomactor } : {}),
    ...(p.body !== undefined ? { body: p.body } : {}),
    ...(p.client_message_id !== undefined
      ? { client_message_id: p.client_message_id }
      : {}),
    ...(typeof payload.revision === "number"
      ? { revision: payload.revision }
      : {}),
    ...(typeof payload.position === "number"
      ? { position: payload.position }
      : {}),
  });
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
  const p = payload as unknown as MessageUpdatedPayload;
  store.applyMessageEdited({
    id: p.id,
    channel_id: p.channel_id,
    type: coerceMessageType(p.type),
    ...(Object.hasOwn(payload, "body") ? { body: p.body ?? null } : {}),
    ...(Object.hasOwn(payload, "edited_at")
      ? { edited_at: typeof p.edited_at === "string" ? p.edited_at : null }
      : {}),
    ...(typeof payload.revision === "number"
      ? { revision: payload.revision }
      : {}),
  });
}

function onMessageDeleted(
  store: ChatomStore,
  payload: Record<string, unknown>,
): void {
  if (!isString(payload.id) || !isString(payload.channel_id)) {
    return;
  }
  const p = payload as unknown as MessageDeletedPayload;
  store.removeMessage(
    p.channel_id,
    p.id,
    typeof payload.revision === "number" ? payload.revision : undefined,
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
    (payload.data !== undefined && !isRecord(payload.data))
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
    data: p.data ?? {},
    ...(isString(p.type) ? { type: p.type } : {}),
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
  const p = payload as unknown as MemberAddedPayload;
  store.applyMemberAdded(p.channel_id, p.member, coerceRole(p.role));
}

function onMemberRemoved(
  store: ChatomStore,
  payload: Record<string, unknown>,
): void {
  if (!isString(payload.channel_id) || !isActorRef(payload.member)) {
    return;
  }
  const p = payload as unknown as MemberRemovedPayload;
  store.applyMemberRemoved(p.channel_id, p.member);
}

function onMessageRead(
  store: ChatomStore,
  payload: Record<string, unknown>,
): void {
  if (!isString(payload.channel_id) || !isActorRef(payload.reader)) {
    return;
  }
  const p = payload as unknown as MessageReadPayload;
  store.applyMessageRead(
    p.channel_id,
    p.reader,
    typeof p.last_read_message_id === "string" ? p.last_read_message_id : null,
    typeof payload.unread_count === "number" ? payload.unread_count : undefined,
  );
}

function onTyping(
  store: ChatomStore,
  payload: Record<string, unknown>,
  mode: "start" | "stop",
): void {
  if (!isString(payload.channel_id) || !isActorRef(payload.actor)) {
    return;
  }
  const p = payload as unknown as TypingPayload;
  if (mode === "start") {
    store.setTyping(p.channel_id, actorKey(p.actor));
  } else {
    store.clearTyping(p.channel_id, actorKey(p.actor));
  }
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
