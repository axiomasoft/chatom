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
import { safeHttpUrl, safeMediaUrl } from "../../core/url.js";

const props = defineProps<{
  /** The extension node (carries `ext`, `instanceId`, `data` snapshot, `fallbackText`). */
  node: ChatomExtensionNode;
  /**
   * The RESOLVED instance data the walker passes (resolved `nodes[]` state
   * merged over the node snapshot). When absent, we read the node snapshot.
   */
  state?: Record<string, unknown> | undefined;
}>();

const str = (v: unknown): string | null => (typeof v === "string" && v.length > 0 ? v : null);
const payload = computed<Record<string, unknown>>(
  () => props.state ?? ((props.node.attrs as { data?: Record<string, unknown> } | undefined)?.data ?? {}),
);
const url = computed(() => safeHttpUrl(payload.value.url) ?? null);
const imageUrl = computed(() => safeMediaUrl(payload.value.imageUrl) ?? null);
const title = computed(() => str(payload.value.title));
const description = computed(() => str(payload.value.description));
const heading = computed(() => title.value ?? (url.value ? null : str(props.node.attrs.fallbackText)));
</script>

<template>
  <component
    :is="url ? 'a' : 'span'"
    class="chatom-extension chatom-link-card"
    :class="{ 'chatom-link-card--unsafe': !url }"
    :data-ext="node.attrs?.ext"
    :href="url ?? undefined"
    :target="url ? '_blank' : undefined"
    :rel="url ? 'noopener noreferrer' : undefined"
  >
    <img
      v-if="url && imageUrl"
      class="chatom-link-card__image"
      :src="imageUrl"
      :alt="title ?? ''"
      loading="lazy"
    >
    <span class="chatom-link-card__body">
      <span
        v-if="heading"
        class="chatom-link-card__title"
      >{{ heading }}</span>
      <span
        v-if="description"
        class="chatom-link-card__description"
      >{{ description }}</span>
      <span
        v-if="url"
        class="chatom-link-card__url"
      >{{ url }}</span>
    </span>
  </component>
</template>
