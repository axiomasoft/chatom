<script setup lang="ts">
/**
 * `TextNode` (Slice 2) — a run of text with optional inline marks.
 *
 * Marks (`bold`/`italic`/`code`) are applied via SEMANTIC classes wrapping the
 * text, never by injecting markup: the text itself is always rendered with Vue
 * text interpolation (`{{ }}`), so it is auto-escaped and there is no `v-html`
 * injection surface — the same no-`v-html` rule the old MessageBody enforced.
 *
 * Unknown marks (forward-compat) are ignored for styling but the text still
 * renders verbatim.
 */
import { computed } from "vue";
import type { ChatomTextMark } from "@chatom/client";

const props = defineProps<{
  /** The literal text to render (escaped by interpolation). */
  text: string;
  /** Inline marks to apply as semantic classes. */
  marks?: ChatomTextMark[] | undefined;
}>();

const has = (mark: ChatomTextMark) => props.marks?.includes(mark) ?? false;

const classes = computed(() => ({
  "chatom-text--bold": has("bold"),
  "chatom-text--italic": has("italic"),
  "chatom-text--code": has("code"),
}));

const hasMarks = computed(
  () => has("bold") || has("italic") || has("code"),
);
</script>

<template>
  <span v-if="hasMarks" class="chatom-text" :class="classes">{{ text }}</span>
  <template v-else>{{ text }}</template>
</template>
