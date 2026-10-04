<script setup lang="ts">
/**
 * `ChatomTheme` (U4a, plan §4.4) — an optional wrapper that applies the
 * `chatom` class (so token defaults resolve) and a `data-chatom-theme` attribute
 * for runtime light/dark, scoped to its subtree. Pure styling — it owns no chat
 * state and is independent of `ChatProvider`.
 *
 * Use the `theme` prop for a controlled value (e.g. driven by `useTheme`), or
 * leave it and flip the attribute yourself. Renders a single wrapping `div`.
 */
import { computed } from "vue";
import type { ChatomTheme } from "./useTheme.js";

const props = withDefaults(
  defineProps<{
    /** The active theme reflected onto `data-chatom-theme`. Defaults to light. */
    theme?: ChatomTheme;
  }>(),
  { theme: "light" },
);

const dataTheme = computed(() => props.theme);
</script>

<template>
  <div
    class="chatom"
    :data-chatom-theme="dataTheme"
  >
    <slot />
  </div>
</template>
