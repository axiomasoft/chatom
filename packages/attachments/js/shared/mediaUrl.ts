/**
 * Protocol allowlist for downloadable/viewable attachment URLs (`http:`/`https:`
 * only; rejects control characters, `mailto:`, `javascript:`, and `data:`).
 */

const CONTROL_CHARS = /[\u0000-\u001F\u007F]/;
const SAFE_PROTOCOL = /^https?:\/\/\S/i;

/** Return a trimmed, protocol-allowlisted attachment URL, or `undefined` when unsafe/absent. */
export function safeAttachmentUrl(value: unknown): string | undefined {
  const raw = typeof value === "string" ? value.trim() : "";
  if (raw === "" || CONTROL_CHARS.test(raw) || !SAFE_PROTOCOL.test(raw)) {
    return undefined;
  }
  const afterScheme = raw.slice(raw.indexOf("://") + 3);
  const authority = afterScheme.split(/[/?#]/, 1)[0] ?? "";
  if (authority.includes("\\")) return undefined;
  try {
    const { protocol } = new URL(raw);
    return protocol === "http:" || protocol === "https:" ? raw : undefined;
  } catch {
    return undefined;
  }
}
