/**
 * Widget barrel (U4c, plan §5) — the embeddable Shell-based widget.
 *
 * `ChatomWidget` is the one-stop component (launcher + shell + window). The
 * individual pieces (`ChatLauncher`, `ChatWindow`, the three Shells) and the two
 * headless helpers (`useFocusTrap`, `useTotalUnread`) are exported too, so a
 * consumer can compose their own widget shape — e.g. a custom launcher driving a
 * `DrawerShell` + `ChatWindow` directly.
 */

export { default as ChatomWidget } from "./ChatomWidget.vue";
export { default as ChatLauncher } from "./ChatLauncher.vue";
export { default as ChatWindow } from "./ChatWindow.vue";
export { default as PopupShell } from "./PopupShell.vue";
export { default as DrawerShell } from "./DrawerShell.vue";
export { default as PageShell } from "./PageShell.vue";

export { useFocusTrap } from "./useFocusTrap.js";
export { useTotalUnread } from "./useTotalUnread.js";
