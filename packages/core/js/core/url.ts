const CONTROL_CHARS = /[\u0000-\u001F\u007F]/;
const HTTP_HTTPS = /^https?:\/\/\S/i;
const RELATIVE_ORIGIN = "https://chatom.invalid";

function isSafeHttpUrl(trimmed: string): boolean {
  if (!HTTP_HTTPS.test(trimmed)) return false;
  const afterScheme = trimmed.slice(trimmed.indexOf("://") + 3);
  const authority = afterScheme.split(/[/?#]/, 1)[0] ?? "";
  if (authority.includes("\\")) return false;
  try {
    const parsed = new URL(trimmed);
    return parsed.protocol === "http:" || parsed.protocol === "https:";
  } catch {
    return false;
  }
}

function isSafeRelativePath(trimmed: string): boolean {
  if (!trimmed.startsWith("/") || trimmed.startsWith("//") || trimmed.startsWith("/\\")) {
    return false;
  }
  try {
    const parsed = new URL(trimmed, RELATIVE_ORIGIN);
    return parsed.origin === RELATIVE_ORIGIN;
  } catch {
    return false;
  }
}

/**
 * Validate an `http:` or `https:` URL (rejecting `mailto:`, `javascript:`, `data:`,
 * protocol-relative URLs, authority backslashes, and control characters).
 */
export function safeHttpUrl(value: unknown): string | undefined {
  if (typeof value !== "string") return undefined;
  const trimmed = value.trim();
  if (trimmed === "" || CONTROL_CHARS.test(trimmed)) return undefined;
  return isSafeHttpUrl(trimmed) ? trimmed : undefined;
}

/**
 * Validate a link target URL for UI rendering (`http:`, `https:`, or `mailto:`).
 * Trims whitespace, rejects control characters, and collapses unsafe schemes (`javascript:`, `data:`, `vbscript:`) to `undefined`.
 */
export function safeLinkUrl(value: unknown): string | undefined {
  if (typeof value !== "string") return undefined;
  const trimmed = value.trim();
  if (trimmed === "" || CONTROL_CHARS.test(trimmed)) return undefined;
  if (isSafeHttpUrl(trimmed)) return trimmed;
  return /^mailto:\S+$/i.test(trimmed) ? trimmed : undefined;
}

/**
 * Validate an image/media source URL (`http:`, `https:`, or single-slash relative path).
 * Rejects control characters, protocol-relative `//` or `/\` URLs, `mailto:`, and scriptable schemes (`javascript:`, `data:`).
 */
export function safeMediaUrl(value: unknown): string | undefined {
  if (typeof value !== "string") return undefined;
  const trimmed = value.trim();
  if (trimmed === "" || CONTROL_CHARS.test(trimmed)) return undefined;
  if (isSafeHttpUrl(trimmed)) return trimmed;
  return isSafeRelativePath(trimmed) ? trimmed : undefined;
}
