/**
 * Store → React reactivity bridge.
 *
 * `@axiomasoft/chatom` exposes its reactive state through its own tiny signal
 * primitive — `ReadableSignal<T>` with a `get()` snapshot and a
 * `subscribe(listener) => unsubscribe` surface. This module is the ONE place
 * that maps that surface onto React; every hook builds on it and none of them
 * re-implement store logic.
 *
 * Bridging discipline:
 *  - We use {@link useSyncExternalStore} — the concurrent-safe, tearing-free way
 *    to subscribe a React component to an external mutable source. `subscribe`
 *    is the signal's own `subscribe`; the snapshot is the signal's value.
 *  - CAVEAT (load-bearing): the client's `derive(...)` signals memoize on the
 *    NOTIFY path (they only fire `subscribe` listeners when `equals` reports a
 *    change) but NOT on the read path — every `signal.get()` re-projects and may
 *    return a fresh array/object. `useSyncExternalStore` calls `getSnapshot` on
 *    every render and `Object.is`-compares the result, so handing it `signal.get`
 *    directly would loop forever ("Maximum update depth exceeded"). We therefore
 *    CACHE the latest value in a ref, seed it once, and only replace it from the
 *    (already-`equals`-gated) subscribe callback — so `getSnapshot` is stable
 *    between real changes and React re-renders only on an actual identity change.
 *    This is the React equivalent of the Vue bridge's "seed once, push on notify".
 */

import { useMemo, useSyncExternalStore } from "react";
import type { ReadableSignal } from "@axiomasoft/chatom";

/**
 * Subscribe to a `@axiomasoft/chatom` signal and return its current value, kept in
 * sync via React's external-store machinery. The subscription is created and
 * torn down by React with the component's lifecycle — no manual unsubscribe.
 *
 * @typeParam T - the signal's value type (kept opaque; never deeply cloned).
 */
export function useSignal<T>(signal: ReadableSignal<T>): T {
  const adapter = useMemo(() => readAdapter(signal, (value) => value), [signal]);
  return useSyncExternalStore(adapter.subscribe, adapter.getSnapshot, adapter.getSnapshot);
}

/**
 * Project a signal through a selector and subscribe to the result. A thin
 * convenience over {@link useSignal} for the common "take a slice now" case.
 *
 * The selector runs on each notification (and on the initial seed), and its
 * result is cached the same way as {@link useSignal} so React only re-renders on
 * an `Object.is` change. A selector that derives a NEW object/array each call
 * still re-renders on every upstream notify — prefer a store selector (e.g.
 * `chat.channel(id).messages`) that the client already memoizes, and use this
 * only for primitive/identity-stable ad-hoc slices.
 *
 * @typeParam T - the source signal's value type.
 * @typeParam U - the projected slice type.
 */
export function useSelector<T, U>(
  signal: ReadableSignal<T>,
  selector: (value: T) => U,
): U {
  const adapter = useMemo(() => readAdapter(signal, selector), [signal, selector]);
  return useSyncExternalStore(adapter.subscribe, adapter.getSnapshot, adapter.getSnapshot);
}

/** Cache external snapshots outside the render function. */
function readAdapter<T, U>(signal: ReadableSignal<T>, selector: (value: T) => U) {
  let value = selector(signal.get());
  return {
    subscribe: (onStoreChange: () => void) =>
      signal.subscribe((next) => {
        const nextValue = selector(next);
        if (!Object.is(value, nextValue)) {
          value = nextValue;
          onStoreChange();
        }
      }),
    getSnapshot: () => value,
  };
}
