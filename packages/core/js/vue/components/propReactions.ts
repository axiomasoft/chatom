/**
 * Internal prop-driven own-reaction helper for message row components.
 *
 * Reads `viewer_state.own_reactions` directly from the reactive message prop
 * instead of registering a per-row `chat.store.subscribe()` listener, keeping
 * optimistic toggling and error rollback intact with zero store listeners.
 */
import { reactive, watch } from "vue";
import type { StoredMessage } from "@axiomasoft/chatom";
import { useChatom } from "../composables/useChatom.js";

export function usePropReactions(getMessage: () => StoredMessage): {
  hasMine: (emoji: string) => boolean;
  toggle: (emoji: string) => Promise<void>;
} {
  const chat = useChatom();
  const mine = reactive(new Set<string>());
  let generation = 0;
  let pending = new Set<string>();

  watch(
    [
      () => getMessage().channel_id,
      () => getMessage().id,
      () => getMessage().viewer_state?.own_reactions,
    ],
    ([, , own]) => {
      generation += 1;
      pending = new Set();
      mine.clear();
      if (Array.isArray(own)) {
        for (const emoji of own) {
          if (typeof emoji === "string") mine.add(emoji);
        }
      }
    },
    { immediate: true, flush: "sync" },
  );

  async function toggle(emoji: string): Promise<void> {
    if (pending.has(emoji)) return;
    const active = pending;
    active.add(emoji);
    const current = generation;
    const had = mine.has(emoji);
    const present = !had;
    const msg = getMessage();
    const handle = chat.channel(msg.channel_id);
    if (present) mine.add(emoji);
    else mine.delete(emoji);
    try {
      await (present ? handle.react(msg.id, emoji) : handle.unreact(msg.id, emoji));
    } catch (error) {
      if (current === generation) {
        if (had) mine.add(emoji);
        else mine.delete(emoji);
      }
      throw error;
    } finally {
      active.delete(emoji);
    }
  }

  return { hasMine: (emoji: string) => mine.has(emoji), toggle };
}
