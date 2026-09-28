<script setup lang="ts">
/**
 * `UnknownNode` (Slice 2) — the GUARANTEED fallback renderer.
 *
 * Every node type without a dedicated renderer resolves here (plan §B): an
 * older/newer server's node type, or an `extension` node whose engine renderer
 * is not registered yet (none exist until Slice 5). It NEVER blanks or throws —
 * that is the whole contract.
 *
 * It renders, in order of preference:
 *   1. `attrs.fallbackText` — the extension's required, author-supplied preview;
 *   2. any inline `content` children (walked by `<ChatomContent>` via the slot),
 *      so a container of an unknown type still shows its readable text;
 *   3. a neutral placeholder naming the unknown type.
 *
 * All text is rendered by interpolation — no `v-html`.
 */
import { computed } from "vue";
import type { ChatomNode } from "@axiomasoft/chatom";

const props = defineProps<{
  /** The node that had no registered renderer. */
  node: ChatomNode;
}>();

/** The node's `attrs.fallbackText`, if any (extension nodes carry it). */
const fallbackText = computed<string | null>(() => {
  const attrs = (props.node as { attrs?: Record<string, unknown> }).attrs;
  const text = attrs?.fallbackText;
  return typeof text === "string" && text.length > 0 ? text : null;
});

/** Whether the node has walkable inline children. */
const hasChildren = computed<boolean>(() => {
  const content = (props.node as { content?: unknown }).content;
  return Array.isArray(content) && content.length > 0;
});
</script>

<template>
  <span
    v-if="fallbackText"
    class="chatom-unknown chatom-unknown--extension"
    :data-node-type="node.type"
  >{{ fallbackText }}</span>
  <span
    v-else-if="hasChildren"
    class="chatom-unknown"
    :data-node-type="node.type"
  ><slot /></span>
  <span
    v-else
    class="chatom-unknown chatom-unknown--placeholder"
    :data-node-type="node.type"
  >[{{ node.type }}]</span>
</template>
