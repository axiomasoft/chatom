/**
 * `Avatar` — a user/channel avatar. Renders the image when a `src` is
 * given (and has not failed to load); otherwise a deterministic initials chip
 * whose background colour is derived from `id`, so the same actor always gets
 * the same colour across the UI.
 *
 * Reuses the SAME `chatom-avatar*` class hooks as `@axiomasoft/chatom/vue`, so the styles
 * come from the shared theme (`@axiomasoft/chatom/vue/style.css`) — no CSS is duplicated.
 *
 * It is also a registry-override point (`Avatar`) — a consumer can replace every
 * avatar at once via `<ChatomComponents overrides={{ Avatar: MyAvatar }}>`. Props
 * are the stable override contract: an override receives the same
 * `{ id, name, src, size }` the default does.
 */

import { useMemo, useState, type CSSProperties, type ReactNode } from "react";
import { safeMedia } from "../content/nodes.js";

/** Props for {@link Avatar} — also the override contract. */
export interface AvatarProps {
  /** Stable id the fallback colour is derived from (user/channel id). */
  id?: string;
  /** Display name; its first letter is the initials fallback. */
  name?: string | null;
  /** Image URL. When absent or it fails to load, initials render instead. */
  src?: string | null;
  /** `sm` shrinks the chip (grouped rows); `md` is the default. */
  size?: "sm" | "md";
}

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

export function Avatar({
  id,
  name,
  src,
  size = "md",
}: AvatarProps): ReactNode {
  const [brokenSource, setBrokenSource] = useState<string | null>(null);
  const safeSrc = safeMedia(src);
  const broken = safeSrc !== undefined && brokenSource === safeSrc;

  const label = name ?? id ?? "";
  const initial = label.trim().charAt(0).toUpperCase() || "?";
  const showImage = safeSrc !== undefined && !broken;

  const hue = useMemo(() => hueFor(id ?? label), [id, label]);

  if (showImage) {
    return (
      <img
        className={`chatom-avatar chatom-avatar--image${size === "sm" ? " chatom-avatar--sm" : ""}`}
        src={safeSrc}
        alt={label}
        loading="lazy"
        onError={() => { setBrokenSource(safeSrc); }}
      />
    );
  }

  const style =
    hue === null
      ? undefined
      : ({ "--chatom-avatar-hue": String(hue) } as CSSProperties);

  const className =
    "chatom-avatar" +
    (size === "sm" ? " chatom-avatar--sm" : "") +
    (hue !== null ? " chatom-avatar--tinted" : "");

  return (
    <span
      className={className}
      style={style}
      title={label || undefined}
      aria-hidden="true"
    >
      {initial}
    </span>
  );
}
