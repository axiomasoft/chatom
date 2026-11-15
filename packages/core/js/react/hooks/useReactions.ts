/**
 * `useReactions` — reactions for one message.
 *
 * The reaction COUNTS live on the message (`reaction_summary`) and are updated
 * live by the realtime → store bridge off `reaction.added` / `reaction.removed`,
 * so the summary is read from `useMessages` like any other field. This hook owns
 * the two write actions plus a `toggle` that adds-or-removes the acting user's
 * own reaction.
 *
 * The server's viewer_state.own_reactions seeds ownership. Local changes remain
 * optimistic until a fresh projection arrives; switching messages resets the set.
 */

import { useCallback, useMemo, useState } from "react";
import type { ChannelId, MessageId } from "@axiomasoft/chatom";
import { useChatom } from "../context.js";
import { useSelector } from "../useSignal.js";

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

  const source = useSelector(chat.store.state, useCallback(
    (state) => state.messages[channelId]?.[messageId]?.viewer_state,
    [channelId, messageId],
  ));
  const scope = useMemo(() => {
    const own = source?.own_reactions;
    return { chat, channelId, messageId, mine: new Set(Array.isArray(own) ? own.filter((emoji): emoji is string => typeof emoji === "string") : []), pending: new Set<string>() };
  }, [chat, channelId, messageId, source]);
  const [local, setLocal] = useState<{ scope: typeof scope; mine: ReadonlySet<string> } | null>(null);
  const mine = local?.scope === scope ? local.mine : scope.mine;

  const change = useCallback(async (emoji: string, present: boolean): Promise<void> => {
    if (scope.pending.has(emoji)) return;
    scope.pending.add(emoji);
    const had = mine.has(emoji);
    const update = (present: boolean) => { setLocal((previous) => {
      const next = new Set(previous?.scope === scope ? previous.mine : mine);
      if (present) next.add(emoji); else next.delete(emoji);
      return { scope, mine: next };
    }); };
    update(present);
    try {
      await (present ? handle.react(messageId, emoji) : handle.unreact(messageId, emoji));
    } catch (error) {
      // A stale request cannot replace the ownership state of a different message.
      setLocal((previous) => {
        if (previous?.scope !== scope) return previous;
        const reverted = new Set(previous.mine);
        if (had) reverted.add(emoji); else reverted.delete(emoji);
        return { scope, mine: reverted };
      });
      throw error;
    } finally {
      scope.pending.delete(emoji);
    }
  }, [scope, mine, handle, messageId]);
  const add = useCallback((emoji: string) => change(emoji, true), [change]);
  const remove = useCallback((emoji: string) => change(emoji, false), [change]);
  const toggle = useCallback((emoji: string) => change(emoji, !mine.has(emoji)), [change, mine]);
  const hasMine = useCallback((emoji: string) => mine.has(emoji), [mine]);
  return { add, remove, toggle, hasMine, mine };
}
