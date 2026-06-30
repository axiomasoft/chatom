<script setup lang="ts">
/**
 * `MentionNode` (Slice 2) — a `@mention` chip.
 *
 * Renders as a clickable `<button>` that emits `mention-click` with the actor
 * id, reusing the existing mention styling (`chatom-mention` /
 * `chatom-mention--link`) and the `mention-click` emit convention from the old
 * MessageBody. Display text is `label ?? "@" + userId` per the document contract.
 *
 * The label is rendered with text interpolation (no `v-html`), so it is always
 * escaped.
 */
import { computed } from "vue";
import type { UserId } from "@chatom/client";

const props = defineProps<{
  /** The mentioned actor id (the document's `attrs.userId`). */
  userId: UserId;
  /** Optional display label; defaults to `@` + userId. */
  label?: string | undefined;
}>();

const emit = defineEmits<{
  /** Fired when the mention chip is clicked, with the actor id. */
  (event: "mention-click", userId: UserId): void;
}>();

const display = computed(() => props.label ?? `@${props.userId}`);
</script>

<template>
  <button
    type="button"
    class="chatom-mention chatom-mention--link"
    @click="emit('mention-click', userId)"
  >{{ display }}</button>
</template>
