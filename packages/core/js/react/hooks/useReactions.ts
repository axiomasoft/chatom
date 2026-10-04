/**
 * `useReactions` (U3 + U4b, plan §3.3 / §1) — reactions for one message.
 *
 * The reaction COUNTS live on the message (`reaction_summary`) and are updated
 * live by the realtime → store bridge off `reaction.added` / `reaction.removed`,
 * so the summary is read from `useMessages` like any other field. This hook owns
 * the two write actions plus a `toggle` that adds-or-removes the acting user's
 * own reaction.
 *
 * "Which emojis are mine" is not in the wire `Message` (the core ships only
 * aggregate counts), so we track the acting user's own reactions LOCALLY here:
 * `toggle` flips the local `mine` set optimistically and issues the matching
 * REST call. The broadcast then drives the count for everyone — so we never
 * double-count our own optimistic bump (the count comes only from the server
 * event; the local set only decides add-vs-remove and the "mine" highlight).
 */

import { useCallback, useMemo, useState } from "react";
import type { ChannelId, MessageId } from "@axiomasoft/chatom";
import { useChatom } from "../context.js";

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
  mine: ReadonlySet<string>;
}

export function useReactions(
  channelId: ChannelId,
  messageId: MessageId,
): UseReactions {
  const chat = useChatom();
  const handle = useMemo(() => chat.channel(channelId), [chat, channelId]);

  // The acting user's own reactions for this message instance. A new Set on each
  // change so React re-renders (Sets are mutated in place otherwise).
  const [mine, setMine] = useState<ReadonlySet<string>>(() => new Set());

  const add = useCallback(
    (emoji: string) => handle.react(messageId, emoji),
    [handle, messageId],
  );
  const remove = useCallback(
    (emoji: string) => handle.unreact(messageId, emoji),
    [handle, messageId],
  );

  const toggle = useCallback(
    async (emoji: string): Promise<void> => {
      const had = mine.has(emoji);
      // Optimistic flip of the "mine" highlight; the count follows the broadcast.
      const next = new Set(mine);
      if (had) {
        next.delete(emoji);
      } else {
        next.add(emoji);
      }
      setMine(next);
      try {
        await (had ? remove(emoji) : add(emoji));
      } catch (error) {
        // Revert the optimistic flip on failure.
        const reverted = new Set(next);
        if (had) {
          reverted.add(emoji);
        } else {
          reverted.delete(emoji);
        }
        setMine(reverted);
        throw error;
      }
    },
    [mine, add, remove],
  );

  const hasMine = useCallback((emoji: string) => mine.has(emoji), [mine]);

  return { add, remove, toggle, hasMine, mine };
}
