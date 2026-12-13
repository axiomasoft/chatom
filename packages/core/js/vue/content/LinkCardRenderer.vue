<script setup lang="ts">
/**
 * `LinkCardRenderer` — the `chatom.link-card` built-in extension.
 *
 * A render-only URL preview card mirroring the core `LinkCardData` payload
 * (`{url, title?, description?, imageUrl?}`). It is registered as a DEFAULT
 * extension renderer, so a stored `chatom.link-card` node renders richly; an
 * UNREGISTERED slug still falls through to `ExtensionFallbackNode`.
 *
 * The card draws from the RESOLVED state when the walker passes it (`state`
 * overriding the node's `attrs.data` snapshot), else from the snapshot directly —
 * render-only kinds carry their whole payload inline, so the snapshot is the
 * source of truth.
 *
 * URL SAFETY: `url` and `imageUrl` are protocol-guarded EXACTLY like `LinkNode`
 * (`SAFE_PROTOCOL` — http/https only for the card; the server already validates
 * starts_with:http://,https://, but we re-guard in depth). An unsafe/absent `url`
 * renders the card INERT (no anchor, never an executable `javascript:`/`data:`
 * href, never a TypeError that blanks the message). An unsafe/absent `imageUrl`
 * simply omits the image. Text interpolation only — no `v-html`.
 */
import { computed } from "vue";
import type { ChatomExtensionNode } from "@axiomasoft/chatom";
import { safeLinkUrl, safeMediaUrl } from "../../core/url.js";

const props = defineProps<{
  /** The extension node (carries `ext`, `instanceId`, `data` snapshot, `fallbackText`). */
  node: ChatomExtensionNode;
  /**
   * The RESOLVED instance data the walker passes (resolved `nodes[]` state
   * merged over the node snapshot). When absent, we read the node snapshot.
   */
  state?: Record<string, unknown> | undefined;
}>();

const payload = computed<Record<string, unknown>>(
  () => props.state ?? ((props.node.attrs as { data?: Record<string, unknown> } | undefined)?.data ?? {}),
);

const url = computed<string | null>(() => safeLinkUrl(payload.value.url) ?? null);
const imageUrl = computed<string | null>(() => safeMediaUrl(payload.value.imageUrl) ?? null);

const title = computed<string | null>(() => {
  const value = payload.value.title;
  return typeof value === "string" && value.length > 0 ? value : null;
});
const description = computed<string | null>(() => {
  const value = payload.value.description;
  return typeof value === "string" && value.length > 0 ? value : null;
});

/**
 * Display label for the inert (no-safe-url) case: the title, else the
 * fallbackText, else a neutral marker — so the card is never blank even when the
 * url is unsafe.
 */
const fallbackText = computed<string | null>(() => {
  const text = props.node.attrs.fallbackText;
  return typeof text === "string" && text.length > 0 ? text : null;
});
</script>

<template>
  <!-- Safe url → an anchor card. -->
  <a
    v-if="url"
    class="chatom-extension chatom-link-card"
    :data-ext="node.attrs?.ext"
    :href="url"
    target="_blank"
    rel="noopener noreferrer"
  >
    <img
      v-if="imageUrl"
      class="chatom-link-card__image"
      :src="imageUrl"
      :alt="title ?? ''"
      loading="lazy"
    >
    <span class="chatom-link-card__body">
      <span
        v-if="title"
        class="chatom-link-card__title"
      >{{ title }}</span>
      <span
        v-if="description"
        class="chatom-link-card__description"
      >{{
        description
      }}</span>
      <span class="chatom-link-card__url">{{ url }}</span>
    </span>
  </a>

  <!-- Unsafe/absent url → an INERT card (no anchor), never throws, never blank. -->
  <span
    v-else
    class="chatom-extension chatom-link-card chatom-link-card--unsafe"
    :data-ext="node.attrs?.ext"
  >
    <span class="chatom-link-card__body">
      <span
        v-if="title"
        class="chatom-link-card__title"
      >{{ title }}</span>
      <span
        v-else-if="fallbackText"
        class="chatom-link-card__title"
      >{{
        fallbackText
      }}</span>
      <span
        v-if="description"
        class="chatom-link-card__description"
      >{{
        description
      }}</span>
    </span>
  </span>
</template>
