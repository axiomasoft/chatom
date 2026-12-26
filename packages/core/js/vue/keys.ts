/**
 * Typed `provide`/`inject` keys. Kept in one module so the
 * provider components and the consuming composables agree on the exact symbol
 * and type without an import cycle.
 */

import { computed, inject, provide, type App, type ComputedRef, type InjectionKey } from "vue";
import type { ChatomChat, MessageId } from "@axiomasoft/chatom";
import {
  formatDayValue,
  formatTimeValue,
  mergeI18n,
  tLabel,
  type I18nOptions,
} from "../shared/i18n.js";
import { useSelector } from "./reactivity.js";

/** Injection key carrying the headless {@link ChatomChat} facade down the tree. */
export const chatomKey: InjectionKey<ChatomChat> = Symbol("chatom");

/** @internal Injection key carrying reactive i18n labels and time/day formatters. */
const i18nKey: InjectionKey<() => I18nOptions> = Symbol("chatom.i18n");

/** @internal Injection key carrying the current channel's pinned message id set from MessageList. */
export const pinsKey: InjectionKey<ComputedRef<ReadonlySet<MessageId>>> = Symbol("chatom.pins");

/** @internal Build a reactive pinned-id Set for one channel via a single selector on `store.state.pins`. */
export function channelPins(
  chat: ChatomChat,
  channelId: () => string,
): ComputedRef<ReadonlySet<MessageId>> {
  const all = useSelector(chat.store.state, (s) => s.pins);
  return computed(() => new Set(all.value?.[channelId()] ?? []));
}

/** @internal Install app-level i18n options when any field is configured. */
export function provideAppI18n(app: App, opts: I18nOptions): void {
  if (opts.labels || opts.formatTime || opts.formatDay) {
    app.provide(i18nKey, () => opts);
  }
}

/** @internal Provide i18n overrides merged over any ancestor i18n config. */
export function provideI18n(get: () => I18nOptions): void {
  const parent = inject(i18nKey, undefined);
  provide(i18nKey, () => mergeI18n(parent?.(), get()));
}

/** @internal Read i18n labels and formatters with default English/locale fallbacks. */
export function useI18n(): {
  t: (key: string, fallback: string) => string;
  time: (iso: string | null | undefined) => string;
  day: (iso: string, key: string, keys?: readonly [string, string]) => string;
} {
  const read = inject(i18nKey, undefined);
  const t = (key: string, fallback: string): string => tLabel(read?.().labels, key, fallback);
  return {
    t,
    time: (iso) => formatTimeValue(iso, read?.().formatTime),
    day: (iso, key, keys) => formatDayValue(iso, key, t, read?.().formatDay, keys),
  };
}
