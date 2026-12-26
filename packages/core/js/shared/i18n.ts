/** Internal i18n label lookup and date/time formatting helpers shared by Vue and React. */
import type { ActorRef } from "@axiomasoft/chatom";
import { dateKey, formatClockTime } from "./time.js";

export interface I18nOptions {
  labels?: Record<string, string> | undefined;
  formatTime?: ((iso: string) => string) | undefined;
  formatDay?: ((iso: string) => string) | undefined;
}

export function tLabel(
  labels: Record<string, string> | undefined,
  key: string,
  fallback: string,
): string {
  return (labels && Object.hasOwn(labels, key) ? labels[key] : undefined) ?? fallback;
}

export function formatTimeValue(
  iso: string | null | undefined,
  formatTime?: (iso: string) => string,
): string {
  return !iso ? "" : formatTime ? formatTime(iso) : formatClockTime(iso);
}

export function formatDayValue(
  iso: string,
  key: string,
  t: (key: string, fallback: string) => string,
  formatDay?: (iso: string) => string,
): string {
  if (formatDay) return formatDay(iso);
  const d = new Date();
  if (key === dateKey(d)) return t("today", "Today");
  d.setDate(d.getDate() - 1);
  if (key === dateKey(d)) return t("yesterday", "Yesterday");
  return new Date(Date.parse(iso)).toLocaleDateString([], {
    day: "numeric",
    month: "short",
    year: "numeric",
  });
}

export function mergeI18n(a: I18nOptions | undefined, b: I18nOptions | undefined): I18nOptions {
  if (!a) return b ?? {};
  if (!b) return a;
  return {
    labels: a.labels || b.labels ? { ...a.labels, ...b.labels } : undefined,
    formatTime: b.formatTime ?? a.formatTime,
    formatDay: b.formatDay ?? a.formatDay,
  };
}

export function adaptTypingNameFor(
  fn: ((userId: string, actor: ActorRef) => string | undefined) | undefined,
): ((raw: string) => string | undefined) | undefined {
  if (!fn) return undefined;
  return (raw) => {
    const i = raw.indexOf(":");
    const actor: ActorRef = i > 0 ? { type: raw.slice(0, i), id: raw.slice(i + 1) } : { type: "user", id: raw };
    return fn(actor.id, actor);
  };
}
