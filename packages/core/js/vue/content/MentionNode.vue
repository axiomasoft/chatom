<script setup lang="ts">
/**
 * `MentionNode` — a `@mention` chip.
 *
 * Renders as a clickable `<button>` that emits `mention-click` with the mentioned
 * {@link ActorRef} (`{ type, id }` — one id of two actor types is two mentions),
 * reusing the existing mention styling (`chatom-mention` / `chatom-mention--link`).
 * Display text falls back to `@` + the id of the actor for an absent OR empty-string
 * label — matching the backend `PlainTextRenderer`, and so an empty label never
 * renders an invisible chip. A node that names no usable actor renders as a
 * plain, non-actionable chip.
 *
 * The label is rendered with text interpolation (no `v-html`), so it is always
 * escaped.
 */
import { computed } from "vue";
import type { ActorRef } from "@axiomasoft/chatom";

const props = defineProps<{
  /** The mentioned actor, resolved from `attrs.actorType`/`attrs.actorId` (or a legacy `userId`); absent when the node names none. */
  actor?: ActorRef | undefined;
  /** Optional display label; an absent or empty value falls back to `@` + the id of the actor. */
  label?: string | undefined;
}>();

const emit = defineEmits</** Fired when the mention chip is clicked, with the mentioned actor. */
(event: "mention-click", actor: ActorRef) => void>();

const display = computed(() =>
  props.label && props.label.length > 0 ? props.label : props.actor !== undefined ? `@${props.actor.id}` : "",
);

function click(): void {
  if (props.actor !== undefined) {
    emit("mention-click", props.actor);
  }
}
</script>

<template>
  <button
    v-if="actor !== undefined"
    type="button"
    class="chatom-mention chatom-mention--link"
    @click="click"
  >
    {{ display }}
  </button>
  <span
    v-else
    class="chatom-mention"
  >
    {{ display }}
  </span>
</template>
