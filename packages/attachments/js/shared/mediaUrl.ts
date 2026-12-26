/**
 * Protocol allowlist for downloadable/viewable attachment URLs (`http:`/`https:`
 * only; rejects control characters, `mailto:`, `javascript:`, and `data:`).
 */

const CONTROL_CHARS = /[\u0000-\u001F\u007F]/;
const SAFE_PROTOCOL = /^https?:\/\/[^/\s?#\\]+(?:[/?#]|$)/i;

/** Return a trimmed, protocol-allowlisted attachment URL, or `undefined` when unsafe/absent. */
export function safeAttachmentUrl(value: unknown): string | undefined {
  const raw = typeof value === "string" ? value.trim() : "";
  if (!raw || CONTROL_CHARS.test(raw) || !SAFE_PROTOCOL.test(raw)) return undefined;
  try {
    new URL(raw);
    return raw;
  } catch {
    return undefined;
  }
}
