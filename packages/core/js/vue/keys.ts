/**
 * Typed `provide`/`inject` keys. Kept in one module so the
 * provider components and the consuming composables agree on the exact symbol
 * and type without an import cycle.
 */

import { inject, provide, type App, type InjectionKey } from "vue";
import type { ChatomChat } from "@axiomasoft/chatom";
import {
  formatDayValue,
  formatTimeValue,
  mergeI18n,
  tLabel,
  type I18nOptions,
} from "../shared/i18n.js";

/** Injection key carrying the headless {@link ChatomChat} facade down the tree. */
export const chatomKey: InjectionKey<ChatomChat> = Symbol("chatom");

/** @internal Injection key carrying reactive i18n labels and time/day formatters. */
const i18nKey: InjectionKey<() => I18nOptions> = Symbol("chatom.i18n");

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
  day: (iso: string, key: string) => string;
} {
  const read = inject(i18nKey, undefined);
  const t = (key: string, fallback: string): string => tLabel(read?.().labels, key, fallback);
  return {
    t,
    time: (iso) => formatTimeValue(iso, read?.().formatTime),
    day: (iso, key) => formatDayValue(iso, key, t, read?.().formatDay),
  };
}
