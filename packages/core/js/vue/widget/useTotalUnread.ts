/**
 * `useTotalUnread` — a reactive sum of the acting user's unread count
 * across every channel in the store, for the launcher's summary badge.
 *
 * It reads the same viewer unread slice `ChannelList` uses for per-row badges
 * (`store.state.unreadCounts?.[channelId][me].unread_count`), so the launcher badge and
 * the list rows always agree. The selector wakes only on a `members` identity
 * change, and `markRead()` updating unread flows straight through to the total.
 */

import { computed, type ComputedRef } from "vue";
import { useChatom } from "../composables/useChatom.js";
import { useSelector } from "../reactivity.js";

/**
 * A reactive total of unread messages for the current user across all channels.
 * Returns `0` when no acting user is set (the launcher then shows no badge).
 */
export function useTotalUnread(): ComputedRef<number> {
  const chat = useChatom();
  const members = useSelector(chat.store.state, (s) => s.unreadCounts ?? {});

  return computed(() => {
    const me = chat.effectiveActor;
    if (me === undefined) {
      return 0;
    }
    const key = `${me.type}:${me.id}`;
    let total = 0;
    for (const channelId of Object.keys(members.value)) {
      total += members.value[channelId]?.[key] ?? 0;
    }
    return total;
  });
}
