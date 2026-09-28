<script setup lang="ts">
/**
 * `PopupShell` (U4c, plan §5.1) — the default Shell: a popover anchored above the
 * launcher in the same viewport corner. It frames `ChatWindow` (passed in via the
 * default slot) with fixed positioning, a card surface, an entrance animation and
 * a mobile breakpoint that expands it to (almost) full-screen.
 *
 * A Shell is intentionally DUMB: it owns ONLY positioning/sizing/animation. It
 * does not know about channels, focus or Esc — that all lives in `ChatWindow`.
 * Swapping `PopupShell` for `DrawerShell` therefore changes the chrome and never
 * the behaviour, which is the whole point of the Shell pattern (plan §5.1).
 *
 * Rendering is gated on `open` so the (lazy-mountable) window leaves no layout or
 * focus residue when closed.
 */
withDefaults(
  defineProps<{
    /** Whether the popup is shown. */
    open?: boolean | undefined;
    /** Viewport corner to anchor to (mirrors the launcher). */
    corner?: "bottom-right" | "bottom-left" | "top-right" | "top-left" | undefined;
  }>(),
  { open: false, corner: "bottom-right" },
);
</script>

<template>
  <Transition name="chatom-popup">
    <div
      v-if="open"
      class="chatom-shell chatom-shell--popup"
      :class="`chatom-shell--popup-${corner}`"
    >
      <slot />
    </div>
  </Transition>
</template>
