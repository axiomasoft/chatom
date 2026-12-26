/**
 * `useChannel` — a reactive wrapper around a {@link ChannelHandle}.
 *
 * Exposes the channel record and its member roster as reactive values, plus the
 * handle itself for actions. The channel record is derived from the channels
 * slice; members are derived from the whole-state signal (the store exposes
 * members only as a snapshot getter, so we project them from state).
 */

import { useMemo } from "react";
import type {
  Channel,
  ChannelHandle,
  ChannelId,
  ChannelMember,
} from "@axiomasoft/chatom";
import { useChatom } from "../context.js";
import { useSignal } from "../useSignal.js";

/** What {@link useChannel} returns. */
export interface UseChannel {
  /** The channel id this view is bound to. */
  id: ChannelId;
  /** The channel record from the store, or `undefined` until it is known. */
  channel: Channel | undefined;
  /** The channel's member roster (reactive). */
  members: readonly ChannelMember[];
  /** The underlying headless handle for per-channel actions. */
  handle: ChannelHandle;
}

export function useChannel(channelId: ChannelId): UseChannel {
  const chat = useChatom();

  const handle = useMemo<ChannelHandle>(
    () => chat.channel(channelId),
    [chat, channelId],
  );

  const state = useSignal(chat.store.state);
  const channel = state.channels[channelId];
  const members = useMemo<readonly ChannelMember[]>(() => {
    const byUser = state.members[channelId];
    return byUser ? Object.values(byUser) : [];
  }, [state, channelId]);

  return { id: channelId, channel, members, handle };
}
