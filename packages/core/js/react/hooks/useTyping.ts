/**
 * `useTyping` — reactive "who is typing" + start/stop actions for
 * one channel. The typing set is an ephemeral store slice fed by the presence
 * channel's `typing.started` / `typing.stopped` events; `start`/`stop` just POST
 * to the core, which fans the event back out. Thin over `ChannelHandle`.
 */

import { useMemo } from "react";
import type { ChannelId, UserId } from "@axiomasoft/chatom";
import { useChatom } from "../context.js";
import { useSignal } from "../useSignal.js";

/** What {@link useTyping} returns. */
export interface UseTyping {
  /** Ids of users currently typing in the channel (reactive). */
  typingUserIds: readonly UserId[];
  /** Signal that the acting user started typing. */
  start: () => Promise<void>;
  /** Signal that the acting user stopped typing. */
  stop: () => Promise<void>;
}

export function useTyping(channelId: ChannelId): UseTyping {
  const chat = useChatom();
  const typingUserIds = useSignal(useMemo(() => chat.store.selectTyping(channelId), [chat, channelId]));
  return {
    typingUserIds,
    start: () => chat.channel(channelId).startTyping(),
    stop: () => chat.channel(channelId).stopTyping(),
  };
}
