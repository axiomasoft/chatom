const CONTROL_CHARS = /[\u0000-\u001F\u007F]/;
const HTTP_HTTPS = /^https?:\/\/\S/i;

/**
 * Validate a link target URL for UI rendering (`http:`, `https:`, or `mailto:`).
 * Trims whitespace, rejects control characters, and collapses unsafe schemes (`javascript:`, `data:`, `vbscript:`) to `undefined`.
 */
export function safeLinkUrl(value: unknown): string | undefined {
  if (typeof value !== "string") return undefined;
  const trimmed = value.trim();
  if (trimmed === "" || CONTROL_CHARS.test(trimmed)) return undefined;
  return HTTP_HTTPS.test(trimmed) || /^mailto:\S/i.test(trimmed) ? trimmed : undefined;
}

/**
 * Validate an image/media source URL (`http:`, `https:`, or single-slash relative path).
 * Rejects control characters, protocol-relative `//` URLs, `mailto:`, and scriptable schemes (`javascript:`, `data:`).
 */
export function safeMediaUrl(value: unknown): string | undefined {
  if (typeof value !== "string") return undefined;
  const trimmed = value.trim();
  if (trimmed === "" || CONTROL_CHARS.test(trimmed)) return undefined;
  if (HTTP_HTTPS.test(trimmed)) return trimmed;
  return trimmed.startsWith("/") && !trimmed.startsWith("//") ? trimmed : undefined;
}
