<script setup lang="ts">
/**
 * `MentionNode` (Slice 2) — a `@mention` chip.
 *
 * Renders as a clickable `<button>` that emits `mention-click` with the actor
 * id, reusing the existing mention styling (`chatom-mention` /
 * `chatom-mention--link`) and the `mention-click` emit convention from the old
 * MessageBody. Display text falls back to `@userId` for an absent OR empty-string
 * label — matching the backend `PlainTextRenderer`, and so an empty label never
 * renders an invisible chip. `userId` may arrive as an int on the wire, so it is
 * stringified before display/emit.
 *
 * The label is rendered with text interpolation (no `v-html`), so it is always
 * escaped.
 */
import { computed } from "vue";
import type { UserId } from "@axiomasoft/chatom";

const props = defineProps<{
  /** The mentioned actor identifier (the document's `attrs.userId`; may be an int on the wire). */
  userId: UserId | number;
  /** Optional display label; an absent or empty value falls back to `@` + userId. */
  label?: string | undefined;
}>();

const emit = defineEmits</** Fired when the mention chip is clicked, with the actor identifier (stringified). */
(event: "mention-click", userId: UserId) => void>();

const userIdStr = computed(() => String(props.userId));

const display = computed(() =>
  props.label && props.label.length > 0 ? props.label : `@${userIdStr.value}`,
);
</script>

<template>
  <button
    type="button"
    class="chatom-mention chatom-mention--link"
    @click="emit('mention-click', userIdStr)"
  >
    {{ display }}
  </button>
</template>
