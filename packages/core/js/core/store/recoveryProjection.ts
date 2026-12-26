/**
 * Projects an authoritative channel {@link RecoverySnapshot} into normalized
 * store state while preserving unsettled local optimistic messages and
 * tombstoning deleted/hidden rows.
 */

import type {
  ActorRef,
  Channel,
  ChannelId,
  ChannelMember,
  MessageId,
  RecoverySnapshot,
  UserId,
} from "../types.js";
import type { NormalizedState, StoredMessage } from "../store.js";
import type { EventDedupTracker } from "./eventDedup.js";
import { emptyStoredMessage, rebuildClientIdIndex, trimWindowInPlace } from "./messageWindow.js";

export function projectRecoverySnapshot(
  currentState: NormalizedState,
  channelId: ChannelId,
  snapshot: RecoverySnapshot,
  maxMessagesPerChannel: number | undefined,
  dedup: EventDedupTracker,
  clientIdIndex: Map<string, MessageId>,
  actorKeyFn: (actor: ActorRef | string) => string,
): NormalizedState {
  const snapshotChannel = snapshot.channel;
  if (snapshotChannel?.id !== channelId) {
    throw new Error("Recovery snapshot channel mismatch.");
  }

  const existingChannel = currentState.channels[channelId];
  const channel: Channel = {
    ...snapshotChannel,
    title:
      typeof snapshotChannel.title === "string" || snapshotChannel.title === null
        ? snapshotChannel.title
        : (existingChannel?.title ?? null),
    locked_at:
      typeof snapshotChannel.locked_at === "string" || snapshotChannel.locked_at === null
        ? snapshotChannel.locked_at
        : (existingChannel?.locked_at ?? null),
    created_at: snapshotChannel.created_at ?? existingChannel?.created_at ?? "",
    updated_at: snapshotChannel.updated_at ?? existingChannel?.updated_at ?? "",
  };

  const reactionCounts = new Map<string, Record<string, number>>();
  for (const reaction of snapshot.reactions) {
    let counts = reactionCounts.get(reaction.message_id);
    if (!counts) {
      counts = Object.create(null) as Record<string, number>;
      reactionCounts.set(reaction.message_id, counts);
    }
    counts[reaction.emoji] = (counts[reaction.emoji] ?? 0) + 1;
  }

  const previousMessages = currentState.messages[channelId] ?? {};
  const byId: Record<MessageId, StoredMessage> = {};
  const ids: MessageId[] = [];
  for (const row of snapshot.messages) {
    if (!row.visible || row.deleted || row.sender === null || row.type === null || row.silent === null) {
      dedup.markMessageDeleted(channelId, row.id);
      continue;
    }
    dedup.clearMessageDeleted(channelId, row.id);
    const previous = previousMessages[row.id];
    const sameSender = previous !== undefined && actorKeyFn(previous.sender) === actorKeyFn(row.sender);
    byId[row.id] = emptyStoredMessage({
      id: row.id,
      channel_id: channelId,
      sender: row.sender,
      type: row.type,
      status: row.status === "pending" || row.status === "hidden" ? "sent" : row.status,
      position: row.position,
      revision: row.revision,
      body: row.body,
      content: row.content,
      nodes: row.nodes ?? [],
      viewer_state: row.viewer_state ?? null,
      silent: row.silent,
      reply_to_id: row.reply_to_id,
      parent_id: row.parent_id,
      reaction_summary: row.reaction_summary !== undefined ? row.reaction_summary : (reactionCounts.get(row.id) ?? null),
      client_message_id: row.client_message_id,
      extra_data: row.extra_data,
      edited_at: row.edited_at,
      created_at: row.created_at,
      updated_at: row.updated_at,
      ...(row.attachments !== undefined ? { attachments: row.attachments } : {}),
      ...(row.sender_kind !== undefined ? { sender_kind: row.sender_kind } : {}),
      ...(sameSender && previous.chatomorigin !== undefined ? { chatomorigin: previous.chatomorigin } : {}),
      ...(sameSender && previous.chatomactor !== undefined ? { chatomactor: previous.chatomactor } : {}),
    });
    ids.push(row.id);
  }

  const settledClientIds = new Set(
    Object.values(byId)
      .map((message) => message.client_message_id)
      .filter((id): id is string => id !== null),
  );
  const pendingIds: MessageId[] = [];
  for (const [id, message] of Object.entries(previousMessages)) {
    if (byId[id] !== undefined) {
      continue;
    }
    if (
      message._local?.status === "pending" ||
      message._local?.status === "failed"
    ) {
      if (settledClientIds.has(message._local.clientMessageId)) continue;
      byId[id] = message;
      pendingIds.push(id);
    }
  }

  const members: Record<UserId, ChannelMember> = {};
  for (const member of snapshot.members) {
    members[actorKeyFn(member.member)] = member;
  }

  pendingIds.push(...ids);
  trimWindowInPlace(byId, pendingIds, maxMessagesPerChannel);
  rebuildClientIdIndex(clientIdIndex, byId);

  return {
    ...currentState,
    channels: { ...currentState.channels, [channelId]: channel },
    channelIds: currentState.channelIds.includes(channelId)
      ? currentState.channelIds
      : [...currentState.channelIds, channelId],
    messages: { ...currentState.messages, [channelId]: byId },
    messageIds: { ...currentState.messageIds, [channelId]: pendingIds },
    members: { ...currentState.members, [channelId]: members },
    pins: {
      ...currentState.pins,
      [channelId]: snapshot.pins.map((pin) => pin.message_id),
    },
    viewerReadPositions: {
      ...currentState.viewerReadPositions,
      [channelId]: snapshot.viewer.last_read_position,
    },
    cursors: {
      ...currentState.cursors,
      [channelId]: {
        nextCursor: snapshot.history_cursor,
        hasMore: snapshot.history_cursor !== null,
        loaded: true,
      },
    },
  };
}
