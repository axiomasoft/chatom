/**
 * `useChannel` — a reactive wrapper around a {@link ChannelHandle}.
 *
 * Exposes the channel record and its member roster as reactive values, plus the
 * handle itself for actions. Both slices use fine-grained {@link useSelector}
 * subscriptions so unrelated store updates do not re-render consumers.
 */

import { useCallback, useMemo } from "react";
import type {
  Channel,
  ChannelHandle,
  ChannelId,
  ChannelMember,
  NormalizedState,
} from "@axiomasoft/chatom";
import { useChatom } from "../context.js";
import { useSelector } from "../useSignal.js";

const EMPTY_MEMBERS: readonly ChannelMember[] = [];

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
  const handle = useMemo<ChannelHandle>(() => chat.channel(channelId), [chat, channelId]);
  const channel = useSelector(
    chat.store.state,
    useCallback((s: NormalizedState) => s.channels[channelId], [channelId]),
  );
  const byUser = useSelector(
    chat.store.state,
    useCallback((s: NormalizedState) => s.members[channelId], [channelId]),
  );
  const members = useMemo<readonly ChannelMember[]>(
    () => (byUser ? Object.values(byUser) : EMPTY_MEMBERS),
    [byUser],
  );

  return { id: channelId, channel, members, handle };
}
