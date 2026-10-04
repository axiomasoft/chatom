<script setup lang="ts">
/**
 * `MessageReactions` (U4b) — the reaction summary strip under a message.
 *
 * Renders one toggle chip per emoji in `reaction_summary` (emoji + count).
 * Clicking a chip toggles the acting user's own reaction via `useReactions`
 * (add when not mine, remove when mine) — the count then follows the
 * `reaction.added`/`reaction.removed` broadcast through the store. The chip is
 * highlighted while the reaction is the acting user's own.
 *
 * Renders nothing when there are no reactions. Override via the
 * `MessageReactions` registry key.
 */
import { computed } from "vue";
import type { StoredMessage } from "@axiomasoft/chatom";
import { useReactions } from "../composables/useReactions.js";

const props = defineProps<{
  /** The message whose reaction summary to render. */
  message: StoredMessage;
}>();

const { toggle, hasMine } = useReactions(
  () => props.message.channel_id,
  () => props.message.id,
);

const entries = computed(() =>
  Object.entries(props.message.reaction_summary ?? {}),
);

function onToggle(emoji: string): void {
  void toggle(emoji);
}
</script>

<template>
  <ul
    v-if="entries.length > 0"
    class="chatom-message__reactions"
  >
    <li
      v-for="[emoji, count] in entries"
      :key="emoji"
      class="chatom-message__reaction"
    >
      <button
        type="button"
        class="chatom-reaction"
        data-testid="reaction"
        :class="{ 'chatom-reaction--mine': hasMine(emoji) }"
        :aria-pressed="hasMine(emoji)"
        :aria-label="`${emoji} ${count}`"
        @click="onToggle(emoji)"
      >
        <span class="chatom-reaction__emoji">{{ emoji }}</span>
        <span class="chatom-reaction__count">{{ count }}</span>
      </button>
    </li>
  </ul>
</template>
