<script setup lang="ts">
/**
 * `TypingIndicator` (U3, plan §3.3) — renders who is currently typing in the
 * channel via `useTyping`. Renders nothing when no one is typing. Override the
 * text via the default slot (receives `{ userIds }`).
 */
import { useTyping } from "../composables/useTyping.js";

const props = defineProps<{
  /** The channel to observe typing for. */
  channelId: string;
}>();

const { typingUserIds } = useTyping(() => props.channelId);
</script>

<template>
  <div
    v-if="typingUserIds.length > 0"
    class="chatom-typing"
    aria-live="polite"
  >
    <slot :user-ids="typingUserIds">
      {{ typingUserIds.join(", ") }} typing…
    </slot>
  </div>
</template>
