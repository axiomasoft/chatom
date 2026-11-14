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

import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from "react";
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

  // `handle.messages` / `handle.cursor` create a fresh `derive` signal on every
  // access, so memoize them per channel — `useSignal` keys its cache on signal
  // identity, and a new signal each render would re-seed/re-subscribe needlessly.
  const messagesSignal = useMemo(() => handle.messages, [handle]);
  const cursorSignal = useMemo(() => handle.cursor, [handle]);
  const messages = useSignal(messagesSignal);
  const cursor = useSignal(cursorSignal);

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<unknown>(null);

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
        const { unsubscribe } = result;
        if (cancelled) {
          unsubscribe();
          return;
        }
        release = unsubscribe;
      })
      .catch((err: unknown) => {
        if (!cancelled) {
          setError(err);
        }
      })
      .finally(() => {
        if (!cancelled) {
          setLoading(false);
        }
      });

    return () => {
      cancelled = true;
      release?.();
    };
  }, [handle]);

  const loadGeneration = useRef(0);
  const activeHandle = useRef<typeof handle | null>(handle);
  useLayoutEffect(() => {
    activeHandle.current = handle;
    return () => { activeHandle.current = null; };
  }, [handle]);

  const loadMore = useCallback(async (): Promise<boolean> => {
    const generation = ++loadGeneration.current;
    const started = handle;
    setLoading(true);
    setError(null);
    try {
      const more = await started.loadMore();
      return generation === loadGeneration.current && activeHandle.current === started ? more : false;
    } catch (err: unknown) {
      if (generation === loadGeneration.current && activeHandle.current === started) {
        setError(err);
      }
      return false;
    } finally {
      if (generation === loadGeneration.current && activeHandle.current === started) {
        setLoading(false);
      }
    }
  }, [handle]);

  return { messages, loading, hasMore: cursor.hasMore, error, loadMore };
}
