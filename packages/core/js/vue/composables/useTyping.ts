/**
 * `useTyping` (U3, plan §3.3) — reactive "who is typing" + start/stop actions for
 * one channel. The typing set is an ephemeral store slice fed by the presence
 * channel's `typing.started` / `typing.stopped` events; `start`/`stop` just POST
 * to the core, which fans the event back out. Thin over `ChannelHandle`.
 */

import { computed, toValue, type MaybeRefOrGetter, type Ref } from "vue";
import type { ChannelId, UserId } from "@axiomasoft/chatom";
import { useChatom } from "./useChatom.js";
import { useSignal } from "../reactivity.js";

/** What {@link useTyping} returns. */
export interface UseTyping {
  /** Ids of users currently typing in the channel (reactive). */
  typingUserIds: Readonly<Ref<readonly UserId[]>>;
  /** Signal that the acting user started typing. */
  start: () => Promise<void>;
  /** Signal that the acting user stopped typing. */
  stop: () => Promise<void>;
}

export function useTyping(channelId: MaybeRefOrGetter<ChannelId>): UseTyping {
  const chat = useChatom();
  const id = computed(() => toValue(channelId));

  // `selectTyping` is granular and memoized; re-deriving on id change is fine
  // because the composable is typically used with a stable channel id.
  const typingUserIds = useSignal(chat.store.selectTyping(id.value));

  return {
    typingUserIds,
    start: () => chat.channel(id.value).startTyping(),
    stop: () => chat.channel(id.value).stopTyping(),
  };
}
