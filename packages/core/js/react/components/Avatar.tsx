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

import { useState, type CSSProperties, type ReactNode } from "react";
import { safeMediaUrl } from "../../core/url.js";
import { resolveAvatarDisplay } from "../../shared/avatar.js";
import { cx } from "../context.js";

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

export function Avatar({
  id,
  name,
  src,
  size = "md",
}: AvatarProps): ReactNode {
  const [brokenSource, setBrokenSource] = useState<string | null>(null);
  const safeSrc = safeMediaUrl(src);
  const { label, initial, hue } = resolveAvatarDisplay(id, name);
  const sm = size === "sm" && "chatom-avatar--sm";

  if (safeSrc !== undefined && brokenSource !== safeSrc) {
    return (
      <img
        className={cx("chatom-avatar chatom-avatar--image", sm)}
        src={safeSrc}
        alt={label}
        loading="lazy"
        onError={() => { setBrokenSource(safeSrc); }}
      />
    );
  }

  return (
    <span
      className={cx("chatom-avatar", sm, hue !== null && "chatom-avatar--tinted")}
      style={hue === null ? undefined : ({ "--chatom-avatar-hue": String(hue) } as CSSProperties)}
      title={label || undefined}
      aria-hidden="true"
    >
      {initial}
    </span>
  );
}
