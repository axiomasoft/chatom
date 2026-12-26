/**
 * `useFocusTrap` — a tiny, dependency-free focus trap for the
 * widget dialog. Keeps Tab/Shift+Tab cycling inside `container` while `active`
 * and moves focus into the window when it opens.
 *
 * Why our own and not `focus-trap`: the surface we need is small — collect the
 * tabbable elements and wrap at the ends — and a crossing-the-window trap is
 * exactly the kind of thing a tiny local function does without pulling a
 * transitive dependency into every consumer bundle.
 *
 * Discipline:
 *  - We re-query tabbables on each Tab (the message list / composer mutate), so
 *    the trap tracks a changing subtree instead of a stale snapshot.
 *  - Esc is NOT handled here — the dialog owns Esc-to-close so the trap stays a
 *    single-responsibility "keep focus inside" helper.
 *  - Focus RETURN on close is NOT handled here either: the window (and this trap)
 *    unmount when the dialog closes, so the owning, still-mounted widget restores
 *    focus to the launcher instead. The trap only guards focus while open.
 *  - All work is guarded on a real DOM (`document`), so SSR import is inert.
 */

import { onScopeDispose, watch, type Ref } from "vue";

/** Elements that can receive keyboard focus, in document order. */
const FOCUSABLE_SELECTOR = [
  "a[href]",
  "button:not([disabled])",
  "textarea:not([disabled])",
  "input:not([disabled])",
  "select:not([disabled])",
  '[tabindex]:not([tabindex="-1"])',
].join(",");

function isHidden(el: HTMLElement): boolean {
  // `hidden`/`disabled` already excluded by the selector; this catches the
  // common `display:none`/`visibility:hidden` cases without depending on
  // `offsetParent` (which is unreliable under `position:fixed` and absent in
  // non-layout DOM test environments).
  if (el.hasAttribute("hidden")) {
    return true;
  }
  const style = typeof getComputedStyle === "function" ? getComputedStyle(el) : null;
  return style ? style.display === "none" || style.visibility === "hidden" : false;
}

function tabbablesIn(container: HTMLElement): HTMLElement[] {
  return Array.from(
    container.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR),
  ).filter((el) => !isHidden(el));
}

/**
 * Trap focus inside `container` while `active` is true.
 *
 * @param container - ref to the dialog root. May be null until mounted.
 * @param active - whether the trap is engaged (the dialog is open).
 */
export function useFocusTrap(
  container: Ref<HTMLElement | null>,
  active: Ref<boolean>,
): void {
  // No DOM (SSR) → nothing to trap. The dialog still renders; the trap is a
  // browser-only enhancement wired up on the client.
  if (typeof document === "undefined") {
    return;
  }

  function onKeydown(event: KeyboardEvent): void {
    if (event.key !== "Tab" || !active.value) {
      return;
    }
    const root = container.value;
    if (!root) {
      return;
    }
    const items = tabbablesIn(root);
    const first = items[0];
    const last = items[items.length - 1];
    if (!first || !last) {
      event.preventDefault();
      root.focus();
      return;
    }
    const rootNode = root.getRootNode();
    const activeEl = (
      rootNode instanceof ShadowRoot || rootNode instanceof Document
        ? rootNode.activeElement
        : document.activeElement
    ) as HTMLElement | null;

    const edge = event.shiftKey ? first : last;
    const next = event.shiftKey ? last : first;
    if (activeEl === edge || activeEl === root || !root.contains(activeEl)) {
      event.preventDefault();
      next.focus();
    }
  }

  watch(
    active,
    (isActive) => {
      if (isActive) {
        document.addEventListener("keydown", onKeydown, true);
        queueMicrotask(() => {
          const root = container.value;
          if (root) (tabbablesIn(root)[0] ?? root).focus();
        });
        return;
      }
      document.removeEventListener("keydown", onKeydown, true);
    },
    { immediate: true, flush: "post" },
  );

  onScopeDispose(() => {
    document.removeEventListener("keydown", onKeydown, true);
  });
}
