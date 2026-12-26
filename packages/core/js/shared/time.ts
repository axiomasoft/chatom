/** Pure timestamp formatting helpers shared by the Vue and React adapters. */

function parseDate(iso: string | null | undefined): Date | null {
  const ms = iso ? Date.parse(iso) : Number.NaN;
  return Number.isNaN(ms) ? null : new Date(ms);
}

export function formatClockTime(iso: string | null | undefined): string {
  const d = parseDate(iso);
  return d ? d.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" }) : "";
}

export function dateKey(d: Date): string {
  return `${String(d.getFullYear())}-${String(d.getMonth())}-${String(d.getDate())}`;
}

export function dayKey(iso: string | null | undefined): string {
  const d = parseDate(iso);
  return d ? dateKey(d) : "";
}
