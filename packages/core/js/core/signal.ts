/**
 * A tiny framework-agnostic reactive primitive — the only "state engine" the
 * reactive layer (U2) needs, with zero runtime dependencies.
 *
 * Decision (plan §3.1.2 / OQ-UI-6): roll a minimal `subscribe`-based signal
 * rather than pull in nanostores/zustand. The store holds one big normalized
 * value; framework adapters (Vue/React, U3) subscribe and map selectors onto
 * their own reactivity. A `subscribe(listener) => unsubscribe` surface is all
 * those adapters need, so a ~40-line emitter keeps the bundle minimal and the
 * Flutter port conceptually trivial.
 */

/** Read the current value of a signal. */
export type SignalReader<T> = () => T;

/** A listener invoked with the new value after every change. */
export type SignalListener<T> = (value: T) => void;

/** Unsubscribe a previously registered listener. Idempotent. */
export type Unsubscribe = () => void;

/** A readable, subscribable value. */
export interface ReadableSignal<T> {
  /** Current value. */
  get: () => T;
  /**
   * Subscribe to changes. The listener is *not* called immediately; it fires on
   * the next change. Returns an {@link Unsubscribe}.
   */
  subscribe: (listener: SignalListener<T>) => Unsubscribe;
}

/** A readable + writable signal. */
export interface Signal<T> extends ReadableSignal<T> {
  /** Replace the value and notify subscribers if it changed. */
  set(value: T): void;
  /** Derive the next value from the current one and set it. */
  update(updater: (current: T) => T): void;
}

/**
 * Create a signal. By default values are compared with `Object.is`; pass a
 * custom `equals` to short-circuit notifications (the store always replaces the
 * whole value object, so the default identity check is exactly right).
 */
export function createSignal<T>(
  initial: T,
  equals: (a: T, b: T) => boolean = Object.is,
): Signal<T> {
  let value = initial;
  const listeners = new Set<SignalListener<T>>();

  return {
    get(): T {
      return value;
    },
    set(next: T): void {
      if (equals(value, next)) {
        return;
      }
      value = next;
      // Snapshot so a listener that (un)subscribes mid-notify is well-defined.
      for (const listener of [...listeners]) {
        listener(value);
      }
    },
    update(updater: (current: T) => T): void {
      this.set(updater(value));
    },
    subscribe(listener: SignalListener<T>): Unsubscribe {
      listeners.add(listener);
      return () => {
        listeners.delete(listener);
      };
    },
  };
}

/**
 * Derive a read-only signal from a source by projecting + memoizing a slice. The
 * derived value only notifies when the projected slice changes (by `equals`), so
 * a selector like `selectMessages(channelId)` does not wake up on unrelated
 * channel mutations — the granular-subscription guard against re-render storm
 * (plan §3.1.2).
 */
export function derive<T, U>(
  source: ReadableSignal<T>,
  project: (value: T) => U,
  equals: (a: U, b: U) => boolean = Object.is,
): ReadableSignal<U> {
  return {
    get(): U {
      return project(source.get());
    },
    subscribe(listener: SignalListener<U>): Unsubscribe {
      let previous = project(source.get());
      return source.subscribe((next) => {
        const projected = project(next);
        if (!equals(previous, projected)) {
          previous = projected;
          listener(projected);
        }
      });
    },
  };
}
