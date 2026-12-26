/** Exact unread counts come from read responses and viewer.read, independently of roster data. */

import { useCallback } from "react";
import type { ActorRef, ChannelId, MessageId, UserId } from "@axiomasoft/chatom";
import { useChatom } from "../context.js";
import { useSignal } from "../useSignal.js";

/** What {@link useReadReceipts} returns. */
export interface UseReadReceipts {
  /** The acting user's unread count for this channel (reactive). */
  unreadCount: number;
  /** Advance the watermark up to `upTo` (or the newest message). */
  markRead: (upTo?: MessageId) => Promise<void>;
}

export function useReadReceipts(
  channelId: ChannelId,
  /** The acting actor or user id; defaults to `chat.effectiveActor` when omitted. */
  ...rest: [actor?: UserId | ActorRef | undefined]
): UseReadReceipts {
  const chat = useChatom();
  const state = useSignal(chat.store.state);
  const target = rest.length > 0 ? rest[0] : chat.effectiveActor;
  const unreadCount = target === undefined
    ? 0
    : (state.unreadCounts?.[channelId]?.[typeof target === "string" ? `user:${target}` : `${target.type}:${target.id}`] ?? 0);

  const markRead = useCallback(
    (upTo?: MessageId) => chat.channel(channelId).markRead(upTo),
    [chat, channelId],
  );

  return { unreadCount, markRead };
}
