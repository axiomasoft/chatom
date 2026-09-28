/**
 * `useChannel` (U3, plan §3.3) — a reactive wrapper around a {@link ChannelHandle}.
 *
 * Exposes the channel record and its member roster as reactive refs, plus the
 * handle itself for actions. The channel record is derived from the channels
 * slice; members are derived from the whole-state signal (the store exposes
 * members only as a snapshot getter, so we project them through `useSelector`).
 *
 * Accepts a plain id or a `Ref`/getter so the caller can switch channels
 * reactively; the derived refs follow the active id.
 */

import { computed, toValue, type MaybeRefOrGetter, type Ref } from "vue";
import type {
  Channel,
  ChannelHandle,
  ChannelId,
  ChannelMember,
} from "@axiomasoft/chatom";
import { useChatom } from "./useChatom.js";
import { useSignal, useSelector } from "../reactivity.js";

/** What {@link useChannel} returns. */
export interface UseChannel {
  /** The channel id this view is bound to. */
  id: Readonly<Ref<ChannelId>>;
  /** The channel record from the store, or `undefined` until it is known. */
  channel: Readonly<Ref<Channel | undefined>>;
  /** The channel's member roster (reactive). */
  members: Readonly<Ref<readonly ChannelMember[]>>;
  /** The underlying headless handle for per-channel actions. */
  handle: Readonly<Ref<ChannelHandle>>;
}

export function useChannel(channelId: MaybeRefOrGetter<ChannelId>): UseChannel {
  const chat = useChatom();

  const id = computed(() => toValue(channelId));
  const handle = computed<ChannelHandle>(() => chat.channel(id.value));

  const channels = useSignal(chat.channels.signal());
  const channel = computed<Channel | undefined>(() =>
    channels.value.find((c) => c.id === id.value),
  );

  // The store exposes members only as a snapshot; project the whole state so the
  // roster stays reactive to member.added / member.removed / message.read.
  const allMembers = useSelector(chat.store.state, (s) => s.members);
  const members = computed<readonly ChannelMember[]>(() => {
    const byUser = allMembers.value[id.value];
    return byUser ? Object.values(byUser) : [];
  });

  return { id, channel, members, handle };
}
