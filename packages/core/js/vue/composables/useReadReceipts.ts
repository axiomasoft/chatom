/**
 * `useReadReceipts` (U3, plan §3.3) — mark-read + reactive unread count for one
 * channel.
 *
 * `markRead(upTo?)` advances the watermark on the core (which broadcasts
 * `message.read`, zeroing the member's unread live). The `unreadCount` is read
 * off the acting member's `unread_count` in the store — kept reactive by
 * projecting the members slice. Thin over `ChannelHandle.markRead`.
 */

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
  /** The acting user's id, used to read their unread count from the roster. */
  userId: MaybeRefOrGetter<UserId | undefined>,
): UseReadReceipts {
  const chat = useChatom();
  const id = computed(() => toValue(channelId));

  const allMembers = useSelector(chat.store.state, (s) => s.members);
  const unreadCount = computed<number>(() => {
    const uid = toValue(userId);
    if (uid === undefined) {
      return 0;
    }
    return allMembers.value[id.value]?.[`user:${uid}`]?.unread_count ?? 0;
  });

  async function markRead(upTo?: MessageId): Promise<void> {
    await chat.channel(id.value).markRead(upTo);
  }

  return { unreadCount, markRead };
}
