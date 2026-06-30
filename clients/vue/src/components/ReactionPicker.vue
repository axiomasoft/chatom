<script setup lang="ts">
/**
 * `ReactionPicker` (U4b) — a compact emoji picker opened by the "react" action.
 *
 * Renders a fixed, configurable set of emoji as buttons; clicking one emits
 * `pick` with the chosen emoji. Keyboard-operable (each emoji is a real
 * `<button>`); Escape emits `close`. Override the whole picker via the
 * `ReactionPicker` registry key — e.g. to drop in a full emoji-mart.
 */
withDefaults(
  defineProps<{
    /** The emoji to offer. Defaults to a small reaction set. */
    emojis?: readonly string[];
  }>(),
  {
    emojis: () => ["👍", "❤️", "😂", "🎉", "😮", "😢", "🙏", "🔥"],
  },
);

const emit = defineEmits<{
  /** The user chose an emoji. */
  (event: "pick", emoji: string): void;
  /** The picker requested to close (Escape / blur). */
  (event: "close"): void;
}>();
</script>

<template>
  <div
    class="chatom-reaction-picker"
    role="menu"
    aria-label="Add reaction"
    @keydown.esc.stop="emit('close')"
  >
    <button
      v-for="emoji in emojis"
      :key="emoji"
      type="button"
      role="menuitem"
      class="chatom-reaction-picker__emoji"
      :aria-label="`React with ${emoji}`"
      @click="emit('pick', emoji)"
    >
      {{ emoji }}
    </button>
  </div>
</template>
