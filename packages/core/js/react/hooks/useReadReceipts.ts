/** Exact unread counts come from read responses and viewer.read, independently of roster data. */

import { useCallback, useMemo } from "react";
import type { ChannelId, MessageId, UserId } from "@axiomasoft/chatom";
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
  /** The acting user's id, used to select their exact unread count. */
  userId: UserId | undefined,
): UseReadReceipts {
  const chat = useChatom();

  const state = useSignal(chat.store.state);
  const unreadCount = useMemo<number>(() => {
    if (userId === undefined) {
      return 0;
    }
    return state.unreadCounts?.[channelId]?.[`user:${userId}`] ?? 0;
  }, [state, channelId, userId]);

  const markRead = useCallback(
    (upTo?: MessageId) => chat.channel(channelId).markRead(upTo),
    [chat, channelId],
  );

  return { unreadCount, markRead };
}
