/**
 * `useReactions` — reactions for one message.
 *
 * The reaction COUNTS live on the message (`reaction_summary`) and are updated
 * live by the realtime → store bridge off `reaction.added` / `reaction.removed`,
 * so the summary is read from `useMessages` like any other field. This composable
 * owns the two write actions plus a `toggle` that adds-or-removes the acting
 * user's own reaction.
 *
 * The server's viewer_state.own_reactions seeds ownership. Local changes remain
 * optimistic until a fresh projection arrives; switching messages resets the set.
 */

import { onScopeDispose, reactive, shallowRef, toValue, watch, type MaybeRefOrGetter } from "vue";
import type { ChannelId, MessageId } from "@axiomasoft/chatom";
import { useChatom } from "./useChatom.js";

/** What {@link useReactions} returns. */
export interface UseReactions {
  /** Add an reaction to the message (idempotent on the core). */
  add: (emoji: string) => Promise<void>;
  /** Remove an reaction from the message (idempotent on the core). */
  remove: (emoji: string) => Promise<void>;
  /**
   * Toggle the acting user's own reaction: add it when not yet mine, remove it
   * when it already is. Updates the local `mine` set optimistically and reverts
   * on a failed REST call.
   */
  toggle: (emoji: string) => Promise<void>;
  /** True when the acting user has reacted with `emoji` (reactive). */
  hasMine: (emoji: string) => boolean;
  /** The acting user's own reactions, by emoji (reactive). */
  readonly mine: ReadonlySet<string>;
}

export function useReactions(
  channelId: MaybeRefOrGetter<ChannelId>,
  messageId: MaybeRefOrGetter<MessageId>,
): UseReactions {
  const chat = useChatom();

  const mine = reactive(new Set<string>());
  const source = shallowRef<unknown>();
  let generation = 0;
  let pending = new Set<string>();
  const sync = () => {
    const own = chat.store.snapshot().messages[toValue(channelId)]?.[toValue(messageId)]?.viewer_state?.own_reactions;
    source.value = own;
  };
  watch([() => toValue(channelId), () => toValue(messageId), source], () => {
    generation += 1;
    pending = new Set();
    mine.clear();
    const own = chat.store.snapshot().messages[toValue(channelId)]?.[toValue(messageId)]?.viewer_state?.own_reactions;
    if (Array.isArray(own)) for (const emoji of own) if (typeof emoji === "string") mine.add(emoji);
  }, { immediate: true, flush: "sync" });
  watch(() => [toValue(channelId), toValue(messageId)], sync, { immediate: true, flush: "sync" });
  onScopeDispose(chat.store.subscribe(sync));

  async function change(emoji: string, present: boolean): Promise<void> {
    if (pending.has(emoji)) return;
    const active = pending;
    active.add(emoji);
    const current = generation;
    const had = mine.has(emoji);
    const handle = chat.channel(toValue(channelId));
    const id = toValue(messageId);
    if (present) mine.add(emoji); else mine.delete(emoji);
    try {
      await (present ? handle.react(id, emoji) : handle.unreact(id, emoji));
    } catch (error) {
      if (current === generation) {
        if (had) mine.add(emoji); else mine.delete(emoji);
      }
      throw error;
    } finally {
      active.delete(emoji);
    }
  }
  const add = (emoji: string) => change(emoji, true);
  const remove = (emoji: string) => change(emoji, false);
  const toggle = (emoji: string) => change(emoji, !mine.has(emoji));
  return { add, remove, toggle, hasMine: (emoji: string) => mine.has(emoji), mine };
}
