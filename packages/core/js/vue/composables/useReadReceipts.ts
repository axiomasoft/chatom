/** Exact unread counts come from read responses and viewer.read, independently of roster data. */

import { computed, toValue, type MaybeRefOrGetter, type Ref } from "vue";
import type { ChannelId, MessageId, UserId } from "@axiomasoft/chatom";
import { useChatom } from "./useChatom.js";
import { useSelector } from "../reactivity.js";

/** What {@link useReadReceipts} returns. */
export interface UseReadReceipts {
  /** The acting user's unread count for this channel (reactive). */
  unreadCount: Readonly<Ref<number>>;
  /** Advance the watermark up to `upTo` (or the newest message). */
  markRead: (upTo?: MessageId) => Promise<void>;
}

export function useReadReceipts(
  channelId: MaybeRefOrGetter<ChannelId>,
  /** The acting user's id, used to select their exact unread count. */
  userId: MaybeRefOrGetter<UserId | undefined>,
): UseReadReceipts {
  const chat = useChatom();
  const id = computed(() => toValue(channelId));

  const allMembers = useSelector(chat.store.state, (s) => s.unreadCounts ?? {});
  const unreadCount = computed<number>(() => {
    const uid = toValue(userId);
    if (uid === undefined) {
      return 0;
    }
    return allMembers.value[id.value]?.[`user:${uid}`] ?? 0;
  });

  async function markRead(upTo?: MessageId): Promise<void> {
    await chat.channel(id.value).markRead(upTo);
  }

  return { unreadCount, markRead };
}
