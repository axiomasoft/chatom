/**
 * `useTheme` (U4a, plan §4.4) — a light runtime light/dark switch for the
 * `@axiomasoft/chatom/vue` token theme.
 *
 * The theme is driven entirely by a `data-chatom-theme` attribute that the dark
 * semantic layer in tokens.css keys off. This composable owns a reactive
 * `theme` ref and reflects it onto a target element's attribute, so flipping the
 * ref re-themes the subtree with no re-render of the component tree.
 *
 * By default it writes to the chat root element (passed in), NOT `<html>`, so a
 * page can host a light app around a dark chat (or vice versa). Pass
 * `target: document.documentElement` to theme the whole document instead.
 */

import {
  onScopeDispose,
  ref,
  watch,
  type Ref,
} from "vue";

/** The two built-in themes. `null` clears the attribute (inherits an ancestor). */
export type ChatomTheme = "light" | "dark";

/** Options for {@link useTheme}. */
export interface UseThemeOptions {
  /** Initial theme. Defaults to `"light"`. */
  initial?: ChatomTheme;
  /**
   * The element to reflect the `data-chatom-theme` attribute onto. A ref or a
   * raw element; when omitted, nothing is reflected until you set `el` yourself
   * (use the returned `el` ref, e.g. bind it on the chat root).
   */
  target?: Ref<HTMLElement | null> | HTMLElement | null;
}

/** What {@link useTheme} returns. */
export interface UseTheme {
  /** The current theme (reactive, writable). */
  theme: Ref<ChatomTheme>;
  /** The element the attribute is reflected onto — bind it with `ref="el"`. */
  el: Ref<HTMLElement | null>;
  /** Flip between light and dark. */
  toggle(): void;
  /** Set the theme explicitly. */
  setTheme(next: ChatomTheme): void;
}

function resolveTarget(
  target: UseThemeOptions["target"],
): Ref<HTMLElement | null> {
  if (target && "value" in (target as Ref<HTMLElement | null>)) {
    return target as Ref<HTMLElement | null>;
  }
  return ref((target as HTMLElement | null) ?? null);
}

export function useTheme(options: UseThemeOptions = {}): UseTheme {
  const theme = ref<ChatomTheme>(options.initial ?? "light");
  const el = resolveTarget(options.target);

  function reflect(): void {
    const node = el.value;
    if (node) {
      node.setAttribute("data-chatom-theme", theme.value);
    }
  }

  watch([theme, el], reflect, { immediate: true, flush: "post" });
  onScopeDispose(() => {
    el.value?.removeAttribute("data-chatom-theme");
  });

  return {
    theme,
    el,
    toggle(): void {
      theme.value = theme.value === "dark" ? "light" : "dark";
    },
    setTheme(next: ChatomTheme): void {
      theme.value = next;
    },
  };
}
