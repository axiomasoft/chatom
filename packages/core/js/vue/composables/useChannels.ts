/**
 * `useChannels` — a reactive view of the channel list.
 *
 * The store slice (`chat.channels.signal()`) drives the reactive `channels` ref
 * immediately, so a list already in the store renders on first paint. On mount
 * we additionally kick off `chat.channels.watch()` to load the first page from
 * the REST API and track `loading`/`error` around it. The bridge keeps the ref
 * in sync afterwards — including realtime-driven mutations to existing channels.
 */

import { onMounted, onScopeDispose, readonly, ref, shallowReadonly, type Ref } from "vue";
import type { Channel } from "@axiomasoft/chatom";
import { useChatom } from "./useChatom.js";
import { useSignal } from "../reactivity.js";

/** What {@link useChannels} returns. */
export interface UseChannels {
  /** The reactive, ordered channel list (store-driven, newest-activity first). */
  channels: Readonly<Ref<readonly Channel[]>>;
  /** True while the first `channels.watch()` load is in flight. */
  loading: Readonly<Ref<boolean>>;
  /** The error thrown by the initial load, if any. */
  error: Readonly<Ref<unknown>>;
  /** Re-run the channel-list load (e.g. after an auth/space change). */
  reload: () => Promise<void>;
}

export function useChannels(): UseChannels {
  const chat = useChatom();

  const channels = useSignal(chat.channels.signal());
  const loading = ref(false);
  const error = ref<unknown>(null);

  let generation = 0;
  onScopeDispose(() => { generation += 1; });

  async function reload(): Promise<void> {
    const request = ++generation;
    loading.value = true;
    error.value = null;
    try {
      await chat.channels.watch();
    } catch (err: unknown) {
      if (request === generation) error.value = err;
    } finally {
      if (request === generation) loading.value = false;
    }
  }

  onMounted(() => {
    void reload();
  });

  return {
    channels: shallowReadonly(channels),
    loading: readonly(loading),
    error: readonly(error),
    reload,
  };
}
