<script setup lang="ts">
/**
 * `ExtensionFallbackNode` — the base renderer for `extension` nodes.
 *
 * An `extension` node without a per-slug renderer renders its required
 * `attrs.fallbackText` (the author-supplied preview). A renderer registered
 * under `attrs.ext` (`provideExtensions({ 'chatom.poll': PollRenderer })`) is
 * preferred by `<ChatomContent>` over this base.
 *
 * Text interpolation only — no `v-html`.
 */
import { computed } from "vue";
import type { ChatomExtensionNode } from "@axiomasoft/chatom";

const props = defineProps<{
  /** The extension node (carries `ext`, `instanceId`, `data`, `fallbackText`). */
  node: ChatomExtensionNode;
}>();

// Defensive: the walker hands us `attrs` unchecked, so a missing or non-string
// `fallbackText` (malformed/hostile data) must not leak `[object Object]` — coerce
// to "" unless it is actually a string. Same for `ext`.
const fallbackText = computed(() => {
  const text = props.node.attrs.fallbackText;
  return typeof text === "string" ? text : "";
});
const ext = computed(() => {
  const value = props.node.attrs.ext;
  return typeof value === "string" ? value : undefined;
});
</script>

<template>
  <span
    class="chatom-extension chatom-extension--fallback"
    :data-ext="ext"
    data-node-type="extension"
  >{{
    fallbackText
  }}</span>
</template>
