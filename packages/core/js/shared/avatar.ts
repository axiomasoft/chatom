/**
 * Pure avatar display derivation shared by the Vue and React `Avatar` components.
 */

/** A deterministic hue (0–359) from `key`, or `null` for an empty key. */
function hueFor(key: string): number | null {
  if (key.length === 0) {
    return null;
  }
  let h = 0;
  for (let i = 0; i < key.length; i += 1) {
    h = (h * 31 + key.charCodeAt(i)) % 360;
  }
  return h;
}

/**
 * Derive the accessible label, single-character initials fallback, and
 * deterministic tint hue (0–359 or `null`) for an actor or channel avatar.
 */
export function resolveAvatarDisplay(
  id: string | undefined,
  name: string | null | undefined,
): { label: string; initial: string; hue: number | null } {
  const label = name ?? id ?? "";
  const initial = label.trim().charAt(0).toUpperCase() || "?";
  const hue = hueFor(id ?? label);
  return { label, initial, hue };
}
