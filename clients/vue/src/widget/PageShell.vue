<script setup lang="ts">
/**
 * `PageShell` (U4c, plan §5.1) — the thin full-page container Shell. For the
 * `/chat` route case: it just fills its parent and lets the SAME `ChatWindow`
 * render edge-to-edge, no popover/drawer chrome. Deliberately minimal (the plan
 * scopes Page to a "thin container") — it exists so the third Shell variant is
 * real and the `variant: 'page'` path is wired, not stubbed.
 *
 * It does not gate on `open` (a page IS the surface); the `open` prop is accepted
 * for a uniform Shell signature and ignored.
 */
defineProps<{
  /** Accepted for a uniform Shell prop signature; a page is always shown. */
  open?: boolean | undefined;
}>();
</script>

<template>
  <div class="chatom-shell chatom-shell--page">
    <slot />
  </div>
</template>
