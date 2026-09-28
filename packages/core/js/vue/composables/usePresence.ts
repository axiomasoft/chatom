/**
 * `usePresence` (U3, plan §3.3) — reactive online-presence ids for one channel.
 * The set is an ephemeral store slice fed off the presence channel. Read-only
 * here; the heartbeat timer that keeps the acting user online is a connection
 * concern owned by the consumer/transport, not this composable.
 */

import { computed, toValue, type MaybeRefOrGetter, type Ref } from "vue";
import type { ChannelId, UserId } from "@axiomasoft/chatom";
import { useChatom } from "./useChatom.js";
import { useSignal } from "../reactivity.js";

/** What {@link usePresence} returns. */
export interface UsePresence {
  /** Ids of users currently online in the channel (reactive). */
  onlineUserIds: Readonly<Ref<readonly UserId[]>>;
}

export function usePresence(channelId: MaybeRefOrGetter<ChannelId>): UsePresence {
  const chat = useChatom();
  const id = computed(() => toValue(channelId));
  const onlineUserIds = useSignal(chat.store.selectPresence(id.value));
  return { onlineUserIds };
}
