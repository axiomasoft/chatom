/**
 * `useTyping` — reactive "who is typing" + start/stop actions for
 * one channel. The typing set is an ephemeral store slice fed by the presence
 * channel's `typing.started` / `typing.stopped` events; `start`/`stop` just POST
 * to the core, which fans the event back out. Thin over `ChannelHandle`.
 */

import { computed, shallowReadonly, shallowRef, toValue, watch, type MaybeRefOrGetter, type Ref } from "vue";
import type { ChannelId, UserId } from "@axiomasoft/chatom";
import { useChatom } from "./useChatom.js";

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
  const typingUserIds = shallowRef<readonly UserId[]>([]);

  // The selector is per channel. A reactive id has to resubscribe; reading
  // `id.value` once would keep the first channel's names on screen.
  watch(id, (next, _previous, onCleanup) => {
    const signal = chat.store.selectTyping(next);
    typingUserIds.value = signal.get();
    onCleanup(signal.subscribe((value) => {
      typingUserIds.value = value;
    }));
  }, { immediate: true });

  return {
    typingUserIds: shallowReadonly(typingUserIds),
    start: () => chat.channel(id.value).startTyping(),
    stop: () => chat.channel(id.value).stopTyping(),
  };
}
