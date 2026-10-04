<script setup lang="ts">
/**
 * `EmojiNode` (Slice 2) — an emoji.
 *
 * Renders the unicode `emoji` when present, otherwise the `:shortcode:` form so
 * an unknown emoji still reads as something (never blank). Attrs are COERCED to
 * strings (a non-string `emoji`/`shortcode` from hostile data must not leak
 * `:[object Object]:`). When NEITHER is a usable string the node renders nothing
 * — no empty `role="img"` chip (an a11y dead-end). Text interpolation only — no
 * `v-html`.
 */
import { computed } from "vue";

const props = defineProps<{
  /** The unicode emoji glyph, if known. */
  emoji?: string | undefined;
  /** A shortcode (without colons), rendered as `:shortcode:` when no glyph. */
  shortcode?: string | undefined;
}>();

/** The emoji glyph as a non-empty string, else null. */
const emoji = computed<string | null>(() =>
  typeof props.emoji === "string" && props.emoji.length > 0 ? props.emoji : null,
);

/** The shortcode as a non-empty string, else null. */
const shortcode = computed<string | null>(() =>
  typeof props.shortcode === "string" && props.shortcode.length > 0
    ? props.shortcode
    : null,
);

const display = computed<string | null>(() => {
  if (emoji.value) {
    return emoji.value;
  }
  if (shortcode.value) {
    return `:${shortcode.value}:`;
  }
  return null;
});

const label = computed(() => shortcode.value ?? emoji.value ?? "emoji");
</script>

<template>
  <span
    v-if="display"
    class="chatom-emoji"
    role="img"
    :aria-label="label"
  >{{
    display
  }}</span>
</template>
