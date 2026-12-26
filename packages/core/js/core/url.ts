const CONTROL_CHARS = /[\u0000-\u001F\u007F]/;
const HTTP_HTTPS = /^https?:\/\/[^/\s?#\\]+(?:[/?#]|$)/i;
const ORIGIN = "https://chatom.invalid";

function clean(value: unknown): string | undefined {
  if (typeof value !== "string") return undefined;
  const trimmed = value.trim();
  return trimmed && !CONTROL_CHARS.test(trimmed) ? trimmed : undefined;
}

function isHttp(trimmed: string): boolean {
  if (!HTTP_HTTPS.test(trimmed)) return false;
  try {
    new URL(trimmed);
    return true;
  } catch {
    return false;
  }
}

/**
 * Validate an `http:` or `https:` URL (rejecting `mailto:`, `javascript:`, `data:`,
 * protocol-relative URLs, authority backslashes, and control characters).
 */
export function safeHttpUrl(value: unknown): string | undefined {
  const s = clean(value);
  return s && isHttp(s) ? s : undefined;
}

/**
 * Validate a link target URL for UI rendering (`http:`, `https:`, or `mailto:`).
 * Trims whitespace, rejects control characters, and collapses unsafe schemes (`javascript:`, `data:`, `vbscript:`) to `undefined`.
 */
export function safeLinkUrl(value: unknown): string | undefined {
  const s = clean(value);
  return s && (isHttp(s) || /^mailto:\S+$/i.test(s)) ? s : undefined;
}

/**
 * Validate an image/media source URL (`http:`, `https:`, or single-slash relative path).
 * Rejects control characters, protocol-relative `//` or `/\` URLs, `mailto:`, and scriptable schemes (`javascript:`, `data:`).
 */
export function safeMediaUrl(value: unknown): string | undefined {
  const s = clean(value);
  if (!s) return undefined;
  if (isHttp(s)) return s;
  if (!s.startsWith("/") || s.startsWith("//") || s.startsWith("/\\")) return undefined;
  try {
    return new URL(s, ORIGIN).origin === ORIGIN ? s : undefined;
  } catch {
    return undefined;
  }
}
