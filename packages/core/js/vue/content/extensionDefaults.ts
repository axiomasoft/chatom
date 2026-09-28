/**
 * The default extension renderers (Slice 5). `<ChatomContent>` installs these
 * UNDER any consumer `provideExtensions` overrides, so a stored in-core
 * render-only extension (`chatom.link-card`, `chatom.image`) renders richly out
 * of the box. An UNREGISTERED slug still falls through to the base `extension`
 * renderer (`ExtensionFallbackNode`, which renders `fallbackText`).
 *
 * Consumers override or extend any slug via `provideExtensions` — the SAME
 * frozen shallow-merge as `provideNodes`, so an override replaces a default.
 */

import type { ExtensionRegistry } from "./extensions.js";
import LinkCardRenderer from "./LinkCardRenderer.vue";
import ImageRenderer from "./ImageRenderer.vue";

/** The default extension-slug → component map, frozen and shared. */
export const DEFAULT_EXTENSIONS: Readonly<ExtensionRegistry> = Object.freeze({
  "chatom.link-card": LinkCardRenderer,
  "chatom.image": ImageRenderer,
});

export { LinkCardRenderer, ImageRenderer };
