const DROP_KEYS = new Set(["noise", "trace_id", "unknown_field"]);

const OMIT_NULL_KEYS = new Set(["reason", "cursor", "prev_cursor"]);

function stringifyIdentifier(key: string): boolean {
  return key === "id" || key.endsWith("_id");
}

function looksLikeTimestamp(value: string): boolean {
  return /^\d{4}-\d{2}-\d{2}T/.test(value);
}

function normalizeTimestamp(value: string): string {
  const dt = new Date(value);
  return dt.toISOString().replace(/\.\d{3}Z$/, "Z");
}

export function normalizeWire(payload: unknown): Record<string, unknown> {
  const normalized = normalizeValue(payload);
  if (normalized === null || typeof normalized !== "object" || Array.isArray(normalized)) {
    throw new Error("Fixture root must normalize to an object.");
  }
  return normalized as Record<string, unknown>;
}

function normalizeValue(value: unknown): unknown {
  if (value === null) {
    return null;
  }

  if (typeof value === "boolean" || typeof value === "number") {
    return value;
  }

  if (typeof value === "string") {
    return looksLikeTimestamp(value) ? normalizeTimestamp(value) : value;
  }

  if (Array.isArray(value)) {
    return value.map((item) => normalizeValue(item));
  }

  if (typeof value === "object") {
    const record = value as Record<string, unknown>;
    const out: Record<string, unknown> = {};
    const keys = Object.keys(record)
      .filter((key) => !DROP_KEYS.has(key))
      .sort();

    for (const key of keys) {
      if (!(key in record)) {
        continue;
      }
      let child = record[key];
      if (child === null && !OMIT_NULL_KEYS.has(key)) {
        continue;
      }
      if (typeof child === "number" && Number.isInteger(child) && stringifyIdentifier(key)) {
        child = String(child);
      }
      out[key] = normalizeValue(child);
    }

    return out;
  }

  throw new Error(`Unsupported fixture value: ${typeof value}`);
}
