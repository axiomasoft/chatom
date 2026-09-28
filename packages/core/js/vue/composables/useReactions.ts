/**
 * `useReactions` (U3 + U4b, plan §3.3 / §1) — reactions for one message.
 *
 * The reaction COUNTS live on the message (`reaction_summary`) and are updated
 * live by the realtime → store bridge off `reaction.added` / `reaction.removed`,
 * so the summary is read from `useMessages` like any other field. This composable
 * owns the two write actions plus a `toggle` that adds-or-removes the acting
 * user's own reaction.
 *
 * "Which emojis are mine" is not in the wire `Message` (the core ships only
 * aggregate counts), so we track the acting user's own reactions LOCALLY here:
 * `toggle` flips the local `mine` set optimistically and issues the matching
 * REST call. The broadcast then drives the count for everyone — so we never
 * double-count our own optimistic bump (the count comes only from the server
 * event, the local set only decides add-vs-remove and the "mine" highlight).
 */

import { reactive, toValue, type MaybeRefOrGetter } from "vue";
import type { ChannelId, MessageId } from "@axiomasoft/chatom";
import { useChatom } from "./useChatom.js";

/** What {@link useReactions} returns. */
export interface UseReactions {
  /** Add an emoji reaction to the message (idempotent on the core). */
  add(emoji: string): Promise<void>;
  /** Remove an emoji reaction from the message (idempotent on the core). */
  remove(emoji: string): Promise<void>;
  /**
   * Toggle the acting user's own reaction: add it when not yet mine, remove it
   * when it already is. Updates the local `mine` set optimistically and reverts
   * on a failed REST call.
   */
  toggle(emoji: string): Promise<void>;
  /** True when the acting user has reacted with `emoji` (reactive). */
  hasMine(emoji: string): boolean;
  /** The acting user's own reactions, by emoji (reactive). */
  readonly mine: ReadonlySet<string>;
}

export function useReactions(
  channelId: MaybeRefOrGetter<ChannelId>,
  messageId: MaybeRefOrGetter<MessageId>,
): UseReactions {
  const chat = useChatom();

  // Reactive set of the acting user's own reactions for this message instance.
  const mine = reactive(new Set<string>());

  function handle() {
    return chat.channel(toValue(channelId));
  }

  async function add(emoji: string): Promise<void> {
    await handle().react(toValue(messageId), emoji);
  }

  async function remove(emoji: string): Promise<void> {
    await handle().unreact(toValue(messageId), emoji);
  }

  async function toggle(emoji: string): Promise<void> {
    const had = mine.has(emoji);
    // Optimistic flip of the "mine" highlight; the count follows the broadcast.
    if (had) {
      mine.delete(emoji);
    } else {
      mine.add(emoji);
    }
    try {
      await (had ? remove(emoji) : add(emoji));
    } catch (error) {
      // Revert the optimistic flip on failure.
      if (had) {
        mine.add(emoji);
      } else {
        mine.delete(emoji);
      }
      throw error;
    }
  }

  return {
    add,
    remove,
    toggle,
    hasMine: (emoji: string) => mine.has(emoji),
    mine: mine as ReadonlySet<string>,
  };
}
