/** Pure timestamp formatting helpers shared by the Vue and React adapters. */

let clockFmt: Intl.DateTimeFormat | undefined;
let dayFmt: Intl.DateTimeFormat | undefined;

export function formatClockTime(iso: string | null | undefined): string {
  const ms = Date.parse(iso ?? "");
  return Number.isNaN(ms)
    ? ""
    : (clockFmt ??= new Intl.DateTimeFormat([], { hour: "2-digit", minute: "2-digit" })).format(ms);
}

export function formatCalendarDay(iso: string): string {
  return (dayFmt ??= new Intl.DateTimeFormat([], { day: "numeric", month: "short", year: "numeric" })).format(Date.parse(iso));
}

export function dateKey(d: Date): string {
  return `${String(d.getFullYear())}-${String(d.getMonth())}-${String(d.getDate())}`;
}

export function recentDayKeys(): readonly [string, string] {
  const d = new Date();
  const today = dateKey(d);
  d.setDate(d.getDate() - 1);
  return [today, dateKey(d)];
}

export function dayKey(iso: string | null | undefined): string {
  const ms = Date.parse(iso ?? "");
  return Number.isNaN(ms) ? "" : dateKey(new Date(ms));
}
