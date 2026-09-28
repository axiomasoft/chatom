/**
 * `usePresence` (U3, plan §3.3) — reactive online-presence ids for one channel.
 * The set is an ephemeral store slice fed off the presence channel. Read-only
 * here; the heartbeat timer that keeps the acting user online is a connection
 * concern owned by the consumer/transport, not this hook.
 */

import { useMemo } from "react";
import type { ChannelId, UserId } from "@axiomasoft/chatom";
import { useChatom } from "../context.js";
import { useSignal } from "../useSignal.js";

/** What {@link usePresence} returns. */
export interface UsePresence {
  /** Ids of users currently online in the channel (reactive). */
  onlineUserIds: readonly UserId[];
}

export function usePresence(channelId: ChannelId): UsePresence {
  const chat = useChatom();
  const onlineUserIds = useSignal(
    useMemo(() => chat.store.selectPresence(channelId), [chat, channelId]),
  );
  return { onlineUserIds };
}
