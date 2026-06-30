<script setup lang="ts">
/**
 * `MessageAttachments` (U4b) — renders a message's `attachments[]`.
 *
 *  - `image` → a lazy-loaded thumbnail linking to the full url.
 *  - everything else (`document`/`voice`/`video`) → a file chip with a type icon,
 *    the filename and a human-readable size, linking to the url.
 *
 * Renders nothing when the message has no attachments. Override the whole block
 * via the `MessageAttachments` registry key.
 */
import { computed } from "vue";
import type { Attachment, StoredMessage } from "@chatom/client";

const props = defineProps<{
  /** The message whose attachments to render. */
  message: StoredMessage;
}>();

const attachments = computed<Attachment[]>(() => props.message.attachments ?? []);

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
    return `${bytes} B`;
  }
  const units = ["KB", "MB", "GB"];
  let value = bytes / 1024;
  let unit = 0;
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024;
    unit += 1;
  }
  return `${value.toFixed(value >= 10 ? 0 : 1)} ${units[unit]}`;
}

function label(attachment: Attachment): string {
  return attachment.name ?? attachment.url.split("/").pop() ?? "file";
}
</script>

<template>
  <div v-if="attachments.length > 0" class="chatom-attachments">
    <template v-for="(attachment, i) in attachments" :key="i">
      <a
        v-if="attachment.type === 'image'"
        class="chatom-attachment chatom-attachment--image"
        :href="attachment.url"
        target="_blank"
        rel="noopener noreferrer"
      >
        <img
          class="chatom-attachment__thumb"
          :src="attachment.url"
          :alt="label(attachment)"
          loading="lazy"
        />
      </a>
      <a
        v-else
        class="chatom-attachment chatom-attachment--file"
        :href="attachment.url"
        target="_blank"
        rel="noopener noreferrer"
      >
        <span class="chatom-attachment__icon" aria-hidden="true">
          {{ icon(attachment.type) }}
        </span>
        <span class="chatom-attachment__meta">
          <span class="chatom-attachment__name">{{ label(attachment) }}</span>
          <span class="chatom-attachment__size">{{ size(attachment.size_bytes) }}</span>
        </span>
      </a>
    </template>
  </div>
</template>
