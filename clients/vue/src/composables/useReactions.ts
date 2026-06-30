/**
 * `useReactions` (U3, plan §3.3) — add/remove reactions for one message.
 *
 * The reaction summary lives on the message itself (`reaction_summary`) and is
 * updated live by the realtime → store bridge off `reaction.added` /
 * `reaction.removed`, so the count is read from `useMessages` like any other
 * field — this composable only exposes the two write actions. The reactions are
 * REST passthroughs on `ChannelHandle`; the broadcast drives the summary.
 */

import { toValue, type MaybeRefOrGetter } from "vue";
import type { ChannelId, MessageId } from "@chatom/client";
import { useChatom } from "./useChatom.js";

/** What {@link useReactions} returns. */
export interface UseReactions {
  /** Add an emoji reaction to the message (idempotent on the core). */
  add(emoji: string): Promise<void>;
  /** Remove an emoji reaction from the message (idempotent on the core). */
  remove(emoji: string): Promise<void>;
}

export function useReactions(
  channelId: MaybeRefOrGetter<ChannelId>,
  messageId: MaybeRefOrGetter<MessageId>,
): UseReactions {
  const chat = useChatom();

  return {
    add: (emoji: string) =>
      chat.channel(toValue(channelId)).react(toValue(messageId), emoji),
    remove: (emoji: string) =>
      chat.channel(toValue(channelId)).unreact(toValue(messageId), emoji),
  };
}
