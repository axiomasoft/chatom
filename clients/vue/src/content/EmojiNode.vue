<script setup lang="ts">
/**
 * `EmojiNode` (Slice 2) — an emoji.
 *
 * Renders the unicode `emoji` when present, otherwise the `:shortcode:` form so
 * an unknown emoji still reads as something (never blank). Text interpolation
 * only — no `v-html`.
 */
import { computed } from "vue";

const props = defineProps<{
  /** The unicode emoji glyph, if known. */
  emoji?: string | undefined;
  /** A shortcode (without colons), rendered as `:shortcode:` when no glyph. */
  shortcode?: string | undefined;
}>();

const display = computed(() => {
  if (props.emoji) {
    return props.emoji;
  }
  if (props.shortcode) {
    return `:${props.shortcode}:`;
  }
  return "";
});

const label = computed(() => props.shortcode ?? props.emoji ?? "emoji");
</script>

<template>
  <span class="chatom-emoji" role="img" :aria-label="label">{{ display }}</span>
</template>
