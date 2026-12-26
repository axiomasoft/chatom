/** Exact unread counts come from read responses and viewer.read, independently of roster data. */

import { useCallback } from "react";
import type { ActorRef, ChannelId, MessageId, NormalizedState, UserId } from "@axiomasoft/chatom";
import { useChatom } from "../context.js";
import { useSelector } from "../useSignal.js";

/** What {@link useReadReceipts} returns. */
export interface UseReadReceipts {
  /** The acting user's unread count for this channel (reactive). */
  unreadCount: number;
  /** Advance the watermark up to `upTo` (or the newest message). */
  markRead: (upTo?: MessageId) => Promise<void>;
}

export function useReadReceipts(
  channelId: ChannelId,
  /** The acting actor-ref or identifier; defaults to `chat.effectiveActor` when omitted. */
  ...rest: [actor?: UserId | ActorRef | undefined]
): UseReadReceipts {
  const chat = useChatom();
  const target = rest.length > 0 ? rest[0] : chat.effectiveActor;
  const actorKey = typeof target === "string"
    ? `user:${target}`
    : target
      ? `${target.type}:${target.id}`
      : "";
  const unreadCount = useSelector(
    chat.store.state,
    useCallback(
      (s: NormalizedState) => (actorKey ? (s.unreadCounts?.[channelId]?.[actorKey] ?? 0) : 0),
      [channelId, actorKey],
    ),
  );

  return { unreadCount, markRead: (upTo?: MessageId) => chat.channel(channelId).markRead(upTo) };
}
