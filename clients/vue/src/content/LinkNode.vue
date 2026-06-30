<script setup lang="ts">
/**
 * `LinkNode` (Slice 2) — a hyperlink wrapping inline content.
 *
 * The anchor opens in a new tab with `rel="noopener noreferrer"` (no opener
 * access, no referrer leak). `href` is already protocol-validated server-side
 * (http/https/mailto only), but we GUARD again here: a non-allowlisted protocol
 * collapses the anchor to a plain inert `<span>` (still renders the children,
 * never an executable `javascript:`/`data:` href). Defence in depth.
 *
 * The link's inline children are walked by `<ChatomContent>` and handed in via
 * the default slot — recursion lives in the walker, not here.
 */
import { computed } from "vue";

const props = defineProps<{
  /** The link target (server-validated; re-guarded below). */
  href: string;
}>();

/** Allowlisted protocols — matches the server's link validation. */
const SAFE_PROTOCOL = /^(https?:|mailto:)/i;

const safeHref = computed(() =>
  SAFE_PROTOCOL.test(props.href.trim()) ? props.href : null,
);
</script>

<template>
  <a
    v-if="safeHref"
    class="chatom-link"
    :href="safeHref"
    target="_blank"
    rel="noopener noreferrer"
  ><slot /></a>
  <span v-else class="chatom-link chatom-link--unsafe"><slot /></span>
</template>
