<script setup lang="ts">
/**
 * `ImageRenderer` — the `chatom.image` attachment extension.
 *
 * A render-only image node mirroring the attachments `ImageData` payload: it references
 * an image ALREADY carried by the message's `attachments[]` via `attachmentIndex`
 * (zero new storage), with optional `alt` text. As a convenience it
 * also accepts a direct image `url` in `data` (e.g. a snapshot card not backed by
 * an attachment).
 *
 * The attachments() factory registers the renderer; an UNREGISTERED slug still
 * falls through to `ExtensionFallbackNode`. The image draws from the RESOLVED
 * state when the walker passes it (`state` overriding the node's `attrs.data`
 * snapshot), else from the snapshot directly.
 *
 * Reuses the `MessageAttachments` image style: a lazy `<img>` inside an anchor
 * with `target=_blank` + `rel="noopener noreferrer"` and an `alt` text. The url
 * is protocol-guarded EXACTLY like `LinkNode` (`SAFE_PROTOCOL`) — an unsafe url is
 * not linked/loaded. A missing/out-of-range `attachmentIndex` (and no direct url)
 * degrades to the `fallbackText` (or a neutral marker) — never throws, never blank.
 * No `v-html`.
 */
import { computed } from "vue";
import type { Attachment, ChatomExtensionNode } from "@axiomasoft/chatom";
import { resolveImageNode } from "../shared/resolveImageNode.js";

const props = defineProps<{
  /** The extension node (carries `ext`, `instanceId`, `data` snapshot, `fallbackText`). */
  node: ChatomExtensionNode;
  /**
   * The RESOLVED instance data the walker passes (resolved `nodes[]` state
   * merged over the node snapshot). When absent, we read the node snapshot.
   */
  state?: Record<string, unknown> | undefined;
  /**
   * The message's `attachments[]`, threaded down by the walker so the node can
   * resolve its `attachmentIndex`. Empty/absent → no attachment-backed image.
   */
  attachments?: readonly Attachment[] | undefined;
}>();

const resolved = computed(() =>
  resolveImageNode(props.node, props.state, props.attachments),
);
const src = computed<string | undefined>(() => resolved.value.src);
const alt = computed<string>(() => resolved.value.alt);
const fallbackText = computed<string>(() => resolved.value.fallbackText);
</script>

<template>
  <!-- Resolvable, safe image → a lazy thumbnail linking to the full url. -->
  <a
    v-if="src"
    class="chatom-extension chatom-image"
    :data-ext="node.attrs?.ext"
    :href="src"
    target="_blank"
    rel="noopener noreferrer"
  >
    <img
      class="chatom-image__img"
      :src="src"
      :alt="alt"
      loading="lazy"
    >
  </a>

  <!-- No resolvable image → degrade to fallbackText / neutral marker, never blank. -->
  <span
    v-else
    class="chatom-extension chatom-image chatom-image--missing"
    :data-ext="node.attrs?.ext"
  >{{ fallbackText }}</span>
</template>

<style src="../style.css"></style>
