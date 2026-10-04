<script setup lang="ts">
/**
 * `TextNode` (Slice 2) — a run of text with optional inline marks.
 *
 * Marks (`bold`/`italic`/`code`) are applied via SEMANTIC classes wrapping the
 * text, never by injecting markup: the text itself is always rendered with Vue
 * text interpolation (`{{ }}`), so it is auto-escaped and there is no `v-html`
 * injection surface — the same no-`v-html` rule the old MessageBody enforced.
 *
 * Mark shape: the canonical/wire form is an OBJECT `{ type: "bold" }` — the same
 * shape the backend `DocumentValidator` persists. We detect a mark by its
 * `type`, but `markType()` NORMALIZES defensively: it accepts either an object
 * `{type}` or a bare string (legacy/hostile data), so unexpected data never
 * breaks the render. Unknown mark types (forward-compat) are ignored for styling
 * but the text still renders verbatim.
 */
import { computed } from "vue";
import type { ChatomTextMark } from "@axiomasoft/chatom";

const props = defineProps<{
  /** The literal text to render (escaped by interpolation). */
  text: string;
  /** Inline marks to apply as semantic classes (object `{type}` shape). */
  marks?: ChatomTextMark[] | undefined;
}>();

/**
 * The mark's type string, normalized: an object `{type}` yields its `type`, a
 * bare string is taken verbatim. Anything else yields `undefined` (ignored).
 */
const markType = (mark: unknown): string | undefined => {
  if (typeof mark === "string") {
    return mark;
  }
  if (mark && typeof mark === "object") {
    const type = (mark as { type?: unknown }).type;
    return typeof type === "string" ? type : undefined;
  }
  return undefined;
};

const has = (type: "bold" | "italic" | "code") =>
  props.marks?.some((mark) => markType(mark) === type) ?? false;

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
  <span
    v-if="hasMarks"
    class="chatom-text"
    :class="classes"
  >{{ text }}</span>
  <template v-else>
    {{ text }}
  </template>
</template>
