<script setup lang="ts">
/**
 * `LinkNode` (Slice 2) — a hyperlink wrapping inline content.
 *
 * The anchor opens in a new tab with `rel="noopener noreferrer"` (no opener
 * access, no referrer leak). `href` is already protocol-validated server-side
 * (http/https/mailto only), but we GUARD again here: a non-allowlisted protocol
 * — or a missing/non-string `href` from hostile/legacy data — collapses the
 * anchor to a plain inert `<span>` (still renders the children, never an
 * executable `javascript:`/`data:` href, never a TypeError that would blank the
 * whole message). Defence in depth. The rendered `href` is the TRIMMED+validated
 * value, never the raw prop.
 *
 * The link's inline children are walked by `<ChatomContent>` and handed in via
 * the default slot — recursion lives in the walker, not here.
 */
import { computed } from "vue";

const props = defineProps<{
  /**
   * The link target. Server-validated, but the walker hands us `attrs.href`
   * unchecked, so this is widened to `string | undefined` and re-guarded below:
   * a non-string (`{}`) or absent href is treated as no safe href, never trimmed
   * blindly.
   */
  href?: string | undefined;
}>();

/** Allowlisted protocols — matches the server's link validation. */
const SAFE_PROTOCOL = /^(https?:|mailto:)/i;

const safeHref = computed<string | null>(() => {
  const h = props.href;
  const t = typeof h === "string" ? h.trim() : "";
  return SAFE_PROTOCOL.test(t) ? t : null;
});
</script>

<template>
  <a
    v-if="safeHref"
    class="chatom-link"
    :href="safeHref"
    target="_blank"
    rel="noopener noreferrer"
  ><slot /></a>
  <span
    v-else
    class="chatom-link chatom-link--unsafe"
  ><slot /></span>
</template>
