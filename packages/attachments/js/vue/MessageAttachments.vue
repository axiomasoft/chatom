<script setup lang="ts">
/**
 * `MessageAttachments` — renders a message's `attachments[]` (the core `FileReference` slot).
 *
 *  - `image` → a lazy-loaded thumbnail linking to the full url.
 *  - everything else (`document`/`voice`/`video`) → a file chip with a type icon,
 *    the filename and a human-readable size, linking to the url.
 *
 * Renders nothing when there are no files. Core message rows render it only when
 * `attachments()` is registered; without the module a message shows no file list.
 *
 * The attachment `url` is GUARDED with the same `SAFE_PROTOCOL` allowlist as
 * `LinkNode.vue` (http/https — `data:`/`javascript:` are
 * never bound to a live `href`/`src`): an unsafe url degrades to an INERT chip
 * (no anchor, no img load), so a hostile attachment url can't yield a live
 * `javascript:`/`data:` href. Never `v-html`.
 */
import { computed } from "vue";
import type { Attachment, FileReference } from "@axiomasoft/chatom";

const props = defineProps<{
  /** The files of the message. */
  files: readonly FileReference[];
}>();

const items = computed(() =>
  props.files.map((attachment) => ({
    attachment,
    url: safeUrl(attachment.url),
  })),
);

/**
 * Allowlisted protocols for an attachment url. Attachments are downloadable/viewable
 * binaries, so http/https only (no `mailto:`, never `data:`/`javascript:`).
 */
const SAFE_PROTOCOL = /^https?:\/\/\S/i;

/** A protocol-allowlisted, trimmed url, or `null` when unsafe/absent. */
function safeUrl(value: unknown): string | null {
  const raw = typeof value === "string" ? value.trim() : "";
  return raw !== "" && !/[\u0000-\u001F\u007F]/.test(raw) && SAFE_PROTOCOL.test(raw) ? raw : null;
}

/** A type → emoji icon for the non-image file chip. */
function icon(type: Attachment["type"]): string {
  switch (type) {
    case "voice":
      return "🎙";
    case "video":
      return "🎬";
    default:
      return "📄";
  }
}

/** Human-readable byte size (`1.2 MB`). */
function size(bytes: number): string {
  if (bytes < 1024) {
    return `${String(bytes)} B`;
  }
  const units = ["KB", "MB", "GB"];
  let value = bytes / 1024;
  let unit = 0;
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024;
    unit += 1;
  }
  return `${value.toFixed(value >= 10 ? 0 : 1)} ${String(units[unit])}`;
}

function label(attachment: Attachment): string {
  if (attachment.name) {
    return attachment.name;
  }
  const segment = attachment.url.split("/").pop();
  return segment && segment.length > 0 ? segment : "file";
}
</script>

<template>
  <div
    v-if="items.length > 0"
    class="chatom-attachments"
  >
    <template
      v-for="({ attachment, url }, i) in items"
      :key="i"
    >
      <!-- image with a SAFE url → a lazy thumbnail linking to the full url. -->
      <a
        v-if="attachment.type === 'image' && url"
        class="chatom-attachment chatom-attachment--image"
        :href="url"
        target="_blank"
        rel="noopener noreferrer"
      >
        <img
          class="chatom-attachment__thumb"
          :src="url"
          :alt="label(attachment)"
          loading="lazy"
        >
      </a>
      <!-- non-image with a SAFE url → a file chip linking to the url. -->
      <a
        v-else-if="url"
        class="chatom-attachment chatom-attachment--file"
        :href="url"
        target="_blank"
        rel="noopener noreferrer"
      >
        <span
          class="chatom-attachment__icon"
          aria-hidden="true"
        >
          {{ icon(attachment.type) }}
        </span>
        <span class="chatom-attachment__meta">
          <span class="chatom-attachment__name">{{ label(attachment) }}</span>
          <span class="chatom-attachment__size">{{ size(attachment.size_bytes) }}</span>
        </span>
      </a>
      <!-- unsafe/absent url → an INERT chip (no anchor, no img load). -->
      <span
        v-else
        class="chatom-attachment chatom-attachment--unsafe"
        :class="
          attachment.type === 'image'
            ? 'chatom-attachment--image'
            : 'chatom-attachment--file'
        "
      >
        <span
          class="chatom-attachment__icon"
          aria-hidden="true"
        >
          {{ icon(attachment.type) }}
        </span>
        <span class="chatom-attachment__meta">
          <span class="chatom-attachment__name">{{ label(attachment) }}</span>
          <span class="chatom-attachment__size">{{ size(attachment.size_bytes) }}</span>
        </span>
      </span>
    </template>
  </div>
</template>

<style src="../files.css"></style>
