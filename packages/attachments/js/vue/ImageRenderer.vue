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
import type { ImageData } from "../generated/index.js";
import { computed } from "vue";
import type { Attachment, ChatomExtensionNode } from "@axiomasoft/chatom";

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

/** Allowlisted image protocols (http/https only; never mailto:/javascript:/data:/control chars). */
const SAFE_PROTOCOL = /^https?:\/\/\S/i;

/** The effective payload: resolved state when present, else the node snapshot. */
const payload = computed<Record<string, unknown>>(
  () => props.state ?? ((props.node.attrs as { data?: Record<string, unknown> } | undefined)?.data ?? {}),
);

/** A protocol-allowlisted, trimmed url, or `null` when unsafe/absent. */
function safeUrl(value: unknown): string | null {
  const raw = typeof value === "string" ? value.trim() : "";
  return raw !== "" && !/[\u0000-\u001F\u007F]/.test(raw) && SAFE_PROTOCOL.test(raw) ? raw : null;
}

/** The referenced attachment, when `attachmentIndex` is in range. */
const attachment = computed<Attachment | null>(() => {
  const index: ImageData["attachmentIndex"] | undefined =
    typeof payload.value.attachmentIndex === "number"
      ? payload.value.attachmentIndex
      : undefined;
  if (typeof index !== "number" || !Number.isInteger(index) || index < 0) {
    return null;
  }
  const list = props.attachments ?? [];
  return list[index] ?? null;
});

/**
 * The image source: the referenced attachment's url, else a direct `url` in the
 * payload — both protocol-guarded. `null` when nothing resolves safely.
 */
const src = computed<string | null>(() => {
  const fromAttachment = attachment.value
    ? safeUrl(attachment.value.url)
    : null;
  if (fromAttachment) {
    return fromAttachment;
  }
  return safeUrl(payload.value.url);
});

/** Alt text: explicit `alt`, else the attachment name, else "" (decorative). */
const alt = computed<string>(() => {
  const explicit = payload.value.alt;
  if (typeof explicit === "string") {
    return explicit;
  }
  const name = attachment.value?.name;
  return typeof name === "string" ? name : "";
});

/** The node's fallbackText, shown when the image cannot be resolved. */
const fallbackText = computed<string | null>(() => {
  const text = props.node.attrs.fallbackText;
  return typeof text === "string" && text.length > 0 ? text : null;
});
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
  >{{ fallbackText ?? "[image]" }}</span>
</template>

<style src="../style.css"></style>
