<script setup lang="ts">
/**
 * `ExtensionFallbackNode` (Slice 2) — the base renderer for `extension` nodes.
 *
 * No per-slug extension renderers exist until Slice 5; until then every
 * `extension` node renders its required `attrs.fallbackText` (the author-supplied
 * preview). This proves the fallback path end-to-end and is the seam Slice 5
 * widens: `provideNodes({ 'chatom.poll': PollRenderer })` will register a renderer
 * keyed by `attrs.ext`, and `<ChatomContent>` will prefer that over this base.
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
// `fallbackText` (hostile/legacy data) must not leak `[object Object]` — coerce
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
