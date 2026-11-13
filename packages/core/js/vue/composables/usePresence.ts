/**
 * `usePresence` — reactive online-presence ids for one channel.
 * The set is an ephemeral store slice fed off the presence channel. Read-only
 * here; the heartbeat timer that keeps the acting user online is a connection
 * concern owned by the consumer/transport, not this composable.
 */

import { computed, readonly, shallowRef, toValue, watch, type MaybeRefOrGetter, type Ref } from "vue";
import type { ChannelId, UserId } from "@axiomasoft/chatom";
import { useChatom } from "./useChatom.js";

/** What {@link usePresence} returns. */
export interface UsePresence {
  /** Ids of users currently online in the channel (reactive). */
  onlineUserIds: Readonly<Ref<readonly UserId[]>>;
}

export function usePresence(channelId: MaybeRefOrGetter<ChannelId>): UsePresence {
  const chat = useChatom();
  const id = computed(() => toValue(channelId));
  const onlineUserIds = shallowRef<readonly UserId[]>([]);

  watch(id, (next, _previous, onCleanup) => {
    const signal = chat.store.selectPresence(next);
    onlineUserIds.value = signal.get();
    onCleanup(signal.subscribe((value) => {
      onlineUserIds.value = value;
    }));
  }, { immediate: true });

  return { onlineUserIds: readonly(onlineUserIds) };
}
