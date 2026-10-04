/**
 * `useReadReceipts` (U3, plan §3.3) — mark-read + reactive unread count for one
 * channel.
 *
 * `markRead(upTo?)` advances the watermark on the core (which broadcasts
 * `message.read`, zeroing the member's unread live). The `unreadCount` is read
 * off the acting member's `unread_count` in the store — kept reactive by
 * subscribing to the members slice. Thin over `ChannelHandle.markRead`.
 */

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
  /** The acting user's id, used to read their unread count from the roster. */
  userId: UserId | undefined,
): UseReadReceipts {
  const chat = useChatom();

  const state = useSignal(chat.store.state);
  const unreadCount = useMemo<number>(() => {
    if (userId === undefined) {
      return 0;
    }
    return state.members[channelId]?.[`user:${userId}`]?.unread_count ?? 0;
  }, [state, channelId, userId]);

  const markRead = useCallback(
    (upTo?: MessageId) => chat.channel(channelId).markRead(upTo),
    [chat, channelId],
  );

  return { unreadCount, markRead };
}
