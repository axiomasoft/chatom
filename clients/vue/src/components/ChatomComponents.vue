<script setup lang="ts">
/**
 * `ChatomComponents` (U4b, plan §4.1) — the component form of
 * {@link provideComponents}. Wrap a subtree and pass an `overrides` map to swap
 * base components everywhere below, scoped to this subtree (nested instances
 * shallow-merge over their ancestor's registry).
 *
 *   <ChatomComponents :overrides="{ Avatar: MyAvatar }">
 *     <ChannelView :channel-id="id" />   <!-- sees MyAvatar -->
 *   </ChatomComponents>
 *
 * Renders only its default slot — it owns no markup of its own.
 */
import { provideComponents, type ComponentOverrides } from "./registry.js";

const props = defineProps<{
  /** The component overrides to provide to the subtree. */
  overrides: ComponentOverrides;
}>();

provideComponents(props.overrides);
</script>

<template>
  <slot />
</template>
