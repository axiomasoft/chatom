/**
 * `useChannels` (U3, plan §3.3) — a reactive view of the channel list.
 *
 * The store slice (`chat.channels.signal()`) drives the reactive `channels`
 * value immediately, so a list already in the store renders on first paint. On
 * mount we additionally kick off `chat.channels.watch()` to load the first page
 * from the REST API and track `loading`/`error` around it. The signal bridge
 * keeps `channels` in sync afterwards — including realtime-driven mutations.
 */

import { useCallback, useEffect, useMemo, useState } from "react";
import type { Channel } from "@axiomasoft/chatom";
import { useChatom } from "../context.js";
import { useSignal } from "../useSignal.js";

/** What {@link useChannels} returns. */
export interface UseChannels {
  /** The reactive, ordered channel list (store-driven, newest-activity first). */
  channels: readonly Channel[];
  /** True while the first `channels.watch()` load is in flight. */
  loading: boolean;
  /** The error thrown by the initial load, if any. */
  error: unknown;
  /** Re-run the channel-list load (e.g. after an auth/space change). */
  reload: () => Promise<void>;
}

export function useChannels(): UseChannels {
  const chat = useChatom();

  // The channels signal is stable for the lifetime of the chat instance.
  const signal = useMemo(() => chat.channels.signal(), [chat]);
  const channels = useSignal(signal);

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<unknown>(null);

  const reload = useCallback(async (): Promise<void> => {
    setLoading(true);
    setError(null);
    try {
      await chat.channels.watch();
    } catch (err: unknown) {
      setError(err);
    } finally {
      setLoading(false);
    }
  }, [chat]);

  useEffect(() => {
    const controller = { cancelled: false };
    void Promise.resolve().then(() => { if (!controller.cancelled) return reload(); });
    return () => { controller.cancelled = true; };
  }, [reload]);

  return { channels, loading, error, reload };
}
