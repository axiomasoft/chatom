<script setup lang="ts">
/**
 * `DrawerShell` (U4c, plan §5.1) — a side sheet Shell. It frames the SAME
 * `ChatWindow` as `PopupShell`, but slides in from the screen edge and spans the
 * full viewport height, with a dimming backdrop. A click on the backdrop closes
 * the drawer (`close`); the backdrop is `aria-hidden` (the dialog inside owns the
 * modal semantics and Esc).
 *
 * Like every Shell it carries no chat logic — only chrome, position and the
 * slide animation. `side` defaults to `right`.
 */
withDefaults(
  defineProps<{
    /** Whether the drawer is shown. */
    open?: boolean | undefined;
    /** Which edge the drawer slides in from. */
    side?: "right" | "left" | undefined;
  }>(),
  { open: false, side: "right" },
);

const emit = defineEmits</** Backdrop click — the owner should close the drawer. */
(event: "close") => void>();
</script>

<template>
  <Transition name="chatom-drawer">
    <div
      v-if="open"
      class="chatom-shell chatom-shell--drawer-root"
    >
      <div
        class="chatom-shell__backdrop"
        aria-hidden="true"
        @click="emit('close')"
      />
      <div
        class="chatom-shell--drawer"
        :class="`chatom-shell--drawer-${side}`"
      >
        <slot />
      </div>
    </div>
  </Transition>
</template>
