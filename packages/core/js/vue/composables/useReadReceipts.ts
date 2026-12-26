/** Exact unread counts come from read responses and viewer.read, independently of roster data. */

import { computed, toValue, type MaybeRefOrGetter, type Ref } from "vue";
import type { ActorRef, ChannelId, MessageId, UserId } from "@axiomasoft/chatom";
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
  /** The acting actor-ref or identifier; defaults to `chat.effectiveActor` when omitted. */
  ...rest: [actor?: MaybeRefOrGetter<UserId | ActorRef | undefined>]
): UseReadReceipts {
  const chat = useChatom();
  const id = computed(() => toValue(channelId));
  const hasActor = rest.length > 0;
  const actorArg = rest[0];

  const allMembers = useSelector(chat.store.state, (s) => s.unreadCounts ?? {});
  const unreadCount = computed<number>(() => {
    const target = hasActor ? toValue(actorArg) : chat.effectiveActor;
    if (target === undefined) {
      return 0;
    }
    const key = typeof target === "string" ? `user:${target}` : `${target.type}:${target.id}`;
    return allMembers.value[id.value]?.[key] ?? 0;
  });

  async function markRead(upTo?: MessageId): Promise<void> {
    await chat.channel(id.value).markRead(upTo);
  }

  return { unreadCount, markRead };
}
