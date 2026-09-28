/**
 * Store → Vue reactivity bridge (U3, plan §3.3).
 *
 * `@axiomasoft/chatom` exposes its reactive state through its own tiny signal
 * primitive — `ReadableSignal<T>` with a `get()` snapshot and a
 * `subscribe(listener) => unsubscribe` surface. This module is the ONE place
 * that maps that surface onto Vue reactivity; every composable builds on it and
 * none of them re-implement store logic.
 *
 * Bridging discipline:
 *  - A signal already memoizes by identity (the store replaces the whole value
 *    object on every mutation, and `derive(...)` short-circuits on `equals`), so
 *    a {@link shallowRef} is exactly right — Vue only needs to re-render on an
 *    identity change, not a deep diff. Deep `ref()` would walk the entire
 *    normalized state on every read and defeat the granular selectors.
 *  - We seed the ref from `signal.get()` synchronously (signals do NOT replay on
 *    subscribe), then push every later value into `ref.value`.
 *  - The subscription is torn down in {@link onScopeDispose}, so a composable
 *    used inside `setup()` cleans up with its component and one used in a
 *    detached `effectScope()` cleans up with that scope. No manual unsubscribe.
 */

import { onScopeDispose, shallowRef, type ShallowRef } from "vue";
import type { ReadableSignal } from "@axiomasoft/chatom";

/**
 * Bridge a `@axiomasoft/chatom` signal to a read-only Vue ref. The ref is seeded
 * with the current value and updated on every signal change; the underlying
 * subscription is released automatically when the active effect scope disposes.
 *
 * @typeParam T - the signal's value type (kept opaque; never deeply reactive).
 */
export function useSignal<T>(signal: ReadableSignal<T>): ShallowRef<T> {
  const state = shallowRef(signal.get()) as ShallowRef<T>;

  const unsubscribe = signal.subscribe((value) => {
    state.value = value;
  });
  onScopeDispose(unsubscribe);

  return state;
}

/**
 * Project a signal through a selector and bridge the result to a Vue ref. A thin
 * convenience over {@link useSignal} for the common "take a slice now" case where
 * the source signal is already granular enough that we only need the latest
 * snapshot mapped once per change.
 *
 * Prefer a store selector (e.g. `chat.channel(id).messages`) when one exists —
 * those memoize on the client side and avoid waking on unrelated mutations. Use
 * this only for ad-hoc derivations that the store does not expose as a signal.
 *
 * @typeParam T - the source signal's value type.
 * @typeParam U - the projected slice type.
 */
export function useSelector<T, U>(
  signal: ReadableSignal<T>,
  selector: (value: T) => U,
): ShallowRef<U> {
  const state = shallowRef(selector(signal.get())) as ShallowRef<U>;

  const unsubscribe = signal.subscribe((value) => {
    state.value = selector(value);
  });
  onScopeDispose(unsubscribe);

  return state;
}
