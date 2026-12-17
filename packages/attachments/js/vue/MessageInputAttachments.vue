<script setup lang="ts">
/**
 * `MessageInputAttachments` — the composer's file input, filling the core composer slot.
 *
 * It wraps the composer row: an attach button opens a file picker, each chosen file is
 * uploaded immediately (`useAttachments`) and shown as a removable preview chip above the
 * row; the core `MessageInput` renders its textarea and send button into the default slot,
 * receives the staged files through `change` and calls `clear()` after sending.
 */
import { computed, ref, watch } from "vue";
import type { MessageAttachmentInput } from "@axiomasoft/chatom";
import { useComposerAttachments } from "./useAttachments.js";

const props = defineProps<{
  /** The channel files are uploaded into. */
  channelId: string;
}>();

const emit = defineEmits<
  /** The staged files and whether an upload is in flight. */
  (event: "change", state: { attachments: MessageAttachmentInput[]; uploading: boolean }) => void
>();

const { staged, uploading, revoked, hasStaged, uploadChosen, remove, clear, clearCaptured } = useComposerAttachments(() => props.channelId);
const attachments = computed(() => staged.value.map((item) => item.input));

watch([attachments, uploading], ([files, uploading]) => {
  emit("change", { attachments: files, uploading });
}, { immediate: true, flush: "sync" });

const fileInput = ref<HTMLInputElement | null>(null);

async function onFilesChosen(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement;
  const files = input.files ? Array.from(input.files) : [];
  // Reset so choosing the same file again re-fires `change`.
  input.value = "";
  await uploadChosen(files);
}

defineExpose({ clear, clearCaptured });
</script>

<template>
  <div
    v-if="hasStaged"
    class="chatom-message-input__attachments"
  >
    <div
      v-for="(item, i) in staged"
      :key="i"
      class="chatom-attachment-preview"
    >
      <img
        v-if="item.input.type === 'image'"
        class="chatom-attachment-preview__thumb"
        :src="item.previewUrl"
        :alt="item.name"
      >
      <span
        v-else
        class="chatom-attachment-preview__icon"
        aria-hidden="true"
      >
        📄
      </span>
      <span class="chatom-attachment-preview__name">{{ item.name }}</span>
      <button
        type="button"
        class="chatom-attachment-preview__remove"
        :aria-label="`Remove ${item.name}`"
        @click="remove(i)"
      >
        ×
      </button>
    </div>
  </div>

  <div class="chatom-message-input__row">
    <button
      type="button"
      class="chatom-message-input__attach"
      aria-label="Attach a file"
      :disabled="uploading || revoked"
      @click="fileInput?.click()"
    >
      📎
    </button>
    <input
      ref="fileInput"
      type="file"
      class="chatom-message-input__file"
      multiple
      :disabled="revoked"
      hidden
      @change="onFilesChosen"
    >
    <slot />
  </div>
</template>

<style src="../composer.css"></style>
