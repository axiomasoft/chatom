/**
 * `useMessages` — the reactive message list for one channel.
 *
 * Bridges the channel's `messages` signal (newest-first, including optimistic
 * `pending`/`failed` rows) to a Vue ref and, on mount, calls `handle.watch()` to
 * load the first history page and arm the realtime subscription. `loadMore()`
 * stitches the next older page via the stored cursor; `hasMore` reflects the
 * cursor signal. The realtime → store bridge (in `@axiomasoft/chatom`) feeds live
 * inserts/edits/deletes straight into the same signal, so nothing here polls.
 *
 * The id may be reactive (a `Ref`/getter); switching it rebinds the signals and
 * re-runs the first-page load for the new channel.
 */

import {
  computed,
  readonly,
  ref,
  shallowReadonly,
  shallowRef,
  toValue,
  watch,
  type MaybeRefOrGetter,
  type Ref,
} from "vue";
import type {
  ChannelId,
  StoredMessage,
  Unsubscribe,
} from "@axiomasoft/chatom";
import { useChatom } from "./useChatom.js";

/** What {@link useMessages} returns. */
export interface UseMessages {
  /** The channel's messages, newest-first (optimistic rows included). */
  messages: Readonly<Ref<readonly StoredMessage[]>>;
  /** True while the first page (or a `loadMore`) is in flight. */
  loading: Readonly<Ref<boolean>>;
  /** Whether more (older) history is known to exist. */
  hasMore: Readonly<Ref<boolean>>;
  /** The error from the most recent load, if any. */
  error: Readonly<Ref<unknown>>;
  /** Load the next older page via the cursor. Resolves `false` at the end. */
  loadMore: () => Promise<boolean>;
}

export function useMessages(channelId: MaybeRefOrGetter<ChannelId>): UseMessages {
  const chat = useChatom();
  const id = computed(() => toValue(channelId));
  const messages = shallowRef<readonly StoredMessage[]>([]);
  const hasMore = ref(false);
  const loading = ref(false);
  const error = ref<unknown>(null);

  let watchEpoch = 0;
  let loadEpoch = 0;

  watch(id, (currentId, _prev, onCleanup) => {
    const generation = ++watchEpoch;
    const handle = chat.channel(currentId);
    const messagesSignal = handle.messages;
    const cursorSignal = handle.cursor;

    messages.value = messagesSignal.get();
    hasMore.value = cursorSignal.get().hasMore;
    const unMsg = messagesSignal.subscribe((next) => { messages.value = next; });
    const unCur = cursorSignal.subscribe((next) => { hasMore.value = next.hasMore; });
    let releaseWatch: Unsubscribe | null = null;

    onCleanup(() => {
      watchEpoch += 1;
      unMsg();
      unCur();
      releaseWatch?.();
    });

    loading.value = true;
    error.value = null;
    handle.watch()
      .then(({ unsubscribe }) => {
        if (generation !== watchEpoch) unsubscribe();
        else releaseWatch = unsubscribe;
      })
      .catch((err: unknown) => { if (generation === watchEpoch) error.value = err; })
      .finally(() => { if (generation === watchEpoch) loading.value = false; });
  }, { immediate: true });

  async function loadMore(): Promise<boolean> {
    const watched = watchEpoch;
    const generation = ++loadEpoch;
    const current = () => watched === watchEpoch && generation === loadEpoch;
    loading.value = true;
    error.value = null;
    try {
      const more = await chat.channel(id.value).loadMore();
      return current() ? more : false;
    } catch (err: unknown) {
      if (current()) error.value = err;
      return false;
    } finally {
      if (current()) loading.value = false;
    }
  }

  return {
    messages: shallowReadonly(messages),
    loading: readonly(loading),
    hasMore: readonly(hasMore),
    error: readonly(error),
    loadMore,
  };
}
