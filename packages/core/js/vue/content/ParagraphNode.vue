<script setup lang="ts">
/**
 * `ParagraphNode` (Slice 2) — a block paragraph.
 *
 * A container node: its inline children are walked by `<ChatomContent>` and
 * handed in via the default slot, so recursion stays in the walker. The element
 * is a `<p>` with the message-body whitespace handling.
 */
</script>

<template>
  <p class="chatom-paragraph">
    <slot />
  </p>
</template>
