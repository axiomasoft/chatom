/**
 * `useMessages` (U3, plan §3.3) — the reactive message list for one channel.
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
  onScopeDispose,
  readonly,
  ref,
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
  loadMore(): Promise<boolean>;
}

export function useMessages(channelId: MaybeRefOrGetter<ChannelId>): UseMessages {
  const chat = useChatom();

  const id = computed(() => toValue(channelId));

  const messages = shallowRef<readonly StoredMessage[]>([]);
  const hasMore = ref(false);
  const loading = ref(false);
  const error = ref<unknown>(null);

  let releaseWatch: Unsubscribe | null = null;
  let unsubscribeSignals: Unsubscribe | null = null;

  function teardown(): void {
    unsubscribeSignals?.();
    unsubscribeSignals = null;
    releaseWatch?.();
    releaseWatch = null;
  }

  /** (Re)bind the store signals + kick off the first-page load for `id.value`. */
  function bind(currentId: ChannelId): void {
    teardown();

    const handle = chat.channel(currentId);
    const messagesSignal = handle.messages;
    const cursorSignal = handle.cursor;

    // Seed synchronously, then track both signals; teardown drops both.
    messages.value = messagesSignal.get();
    hasMore.value = cursorSignal.get().hasMore;
    const unMsg = messagesSignal.subscribe((next) => {
      messages.value = next;
    });
    const unCur = cursorSignal.subscribe((next) => {
      hasMore.value = next.hasMore;
    });
    unsubscribeSignals = () => {
      unMsg();
      unCur();
    };

    loading.value = true;
    error.value = null;
    handle
      .watch()
      .then(({ unsubscribe }) => {
        releaseWatch = unsubscribe;
      })
      .catch((err: unknown) => {
        error.value = err;
      })
      .finally(() => {
        loading.value = false;
      });
  }

  async function loadMore(): Promise<boolean> {
    loading.value = true;
    error.value = null;
    try {
      return await chat.channel(id.value).loadMore();
    } catch (err: unknown) {
      error.value = err;
      return false;
    } finally {
      loading.value = false;
    }
  }

  watch(id, (next) => bind(next), { immediate: true });
  onScopeDispose(teardown);

  return {
    messages: readonly(messages) as Readonly<Ref<readonly StoredMessage[]>>,
    loading: readonly(loading),
    hasMore: readonly(hasMore),
    error: readonly(error) as Readonly<Ref<unknown>>,
    loadMore,
  };
}
