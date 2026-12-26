<script setup lang="ts">
/**
 * `TypingIndicator` — renders who is currently typing in the
 * channel via `useTyping`. Renders nothing when no one is typing. Override the
 * text via the default slot (receives `{ userIds }`).
 */
import { computed } from "vue";
import { useTyping } from "../composables/useTyping.js";
import { useI18n } from "../keys.js";

const props = defineProps<{
  /** The channel to observe typing for. */
  channelId: string;
  /** Optional actor-ref identifier to display name resolver. */
  nameFor?: ((userId: string) => string | undefined) | undefined;
}>();

const { typingUserIds } = useTyping(() => props.channelId);
const { t } = useI18n();
const names = computed(() =>
  typingUserIds.value.map((id) => props.nameFor?.(id) ?? id).join(", "),
);
</script>

<template>
  <div
    v-if="typingUserIds.length > 0"
    class="chatom-typing"
    aria-live="polite"
  >
    <slot :user-ids="typingUserIds">
      {{ names }} {{ t("typing", "typing…") }}
    </slot>
  </div>
</template>
