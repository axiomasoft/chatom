/**
 * `useMessages` — the reactive message list for one channel.
 *
 * Bridges the channel's `messages` signal (newest-first, including optimistic
 * `pending`/`failed` rows) to React and, on mount, calls `handle.watch()` to
 * load the first history page and arm the realtime subscription. `loadMore()`
 * stitches the next older page via the stored cursor; `hasMore` reflects the
 * cursor signal. The realtime → store bridge (in `@axiomasoft/chatom`) feeds live
 * inserts/edits/deletes straight into the same signal, so nothing here polls.
 *
 * Changing `channelId` rebinds the signals and re-runs the first-page load for
 * the new channel; the previous channel's realtime subscription is released.
 */

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import type { ChannelId, StoredMessage, Unsubscribe } from "@axiomasoft/chatom";
import { useChatom } from "../context.js";
import { useSignal } from "../useSignal.js";

/** What {@link useMessages} returns. */
export interface UseMessages {
  /** The channel's messages, newest-first (optimistic rows included). */
  messages: readonly StoredMessage[];
  /** True while the first page (or a `loadMore`) is in flight. */
  loading: boolean;
  /** Whether more (older) history is known to exist. */
  hasMore: boolean;
  /** The error from the most recent load, if any. */
  error: unknown;
  /** Load the next older page via the cursor. Resolves `false` at the end. */
  loadMore: () => Promise<boolean>;
}

export function useMessages(channelId: ChannelId): UseMessages {
  const chat = useChatom();
  const handle = useMemo(() => chat.channel(channelId), [chat, channelId]);
  const messages = useSignal(useMemo(() => handle.messages, [handle]));
  const cursor = useSignal(useMemo(() => handle.cursor, [handle]));

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const loadGeneration = useRef(0);

  // First-page load + realtime subscription, scoped to the active channel.
  useEffect(() => {
    let release: Unsubscribe | null = null;
    let cancelled = false;

    void Promise.resolve().then(() => {
      if (cancelled) return;
      setLoading(true);
      setError(null);
      return handle.watch();
    })
      .then((result) => {
        if (!result) return;
        if (cancelled) result.unsubscribe();
        else release = result.unsubscribe;
      })
      .catch((err: unknown) => { if (!cancelled) setError(err); })
      .finally(() => { if (!cancelled) setLoading(false); });

    return () => {
      cancelled = true;
      loadGeneration.current += 1;
      release?.();
    };
  }, [handle]);

  const loadMore = useCallback(async (): Promise<boolean> => {
    const generation = ++loadGeneration.current;
    setLoading(true);
    setError(null);
    try {
      const more = await handle.loadMore();
      return generation === loadGeneration.current ? more : false;
    } catch (err: unknown) {
      if (generation === loadGeneration.current) setError(err);
      return false;
    } finally {
      if (generation === loadGeneration.current) setLoading(false);
    }
  }, [handle]);

  return { messages, loading, hasMore: cursor.hasMore, error, loadMore };
}
