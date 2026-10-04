<script setup lang="ts">
/**
 * `MessageInput` (U3; enriched in U4b) — the composer.
 *
 * A textarea + submit wired to `useSendMessage`; Enter sends, Shift+Enter inserts
 * a newline. Emits `typing` on the first keystroke of a draft so a parent can
 * drive `useTyping().start`.
 *
 * U4b adds attachments: an attach button opens a file picker, each chosen file is
 * uploaded immediately (`useAttachments` → `attachments.upload`) and shown as a
 * removable preview chip; on send, the staged attachments are folded into the
 * `send({ body, attachments })` body and cleared. A message with at least one
 * attachment can be sent with an empty body (the core allows body-or-attachment).
 */
import { computed, ref } from "vue";
import type { SendMessageInput } from "@axiomasoft/chatom";
import { useSendMessage } from "../composables/useSendMessage.js";
import { useAttachments } from "../composables/useAttachments.js";

const props = defineProps<{
  /** The channel to send into. */
  channelId: string;
  /** Placeholder for the textarea. */
  placeholder?: string;
  /** Hide the attach-file affordance. */
  disableAttachments?: boolean;
}>();

const emit = defineEmits</** Fired when the user begins typing a non-empty draft. */
(event: "typing" | "sent") => void>();

const { send, sending, error } = useSendMessage(() => props.channelId);
const {
  staged,
  uploading,
  hasStaged,
  upload,
  remove,
  clear,
} = useAttachments(() => props.channelId);

const draft = ref("");
const fileInput = ref<HTMLInputElement | null>(null);
let typingSignalled = false;

const canSend = computed(
  () =>
    !sending.value &&
    !uploading.value &&
    (draft.value.trim().length > 0 || hasStaged.value),
);

function onInput(): void {
  if (!typingSignalled && draft.value.trim().length > 0) {
    typingSignalled = true;
    emit("typing");
  }
  if (draft.value.trim().length === 0) {
    typingSignalled = false;
  }
}

function pickFiles(): void {
  fileInput.value?.click();
}

async function onFilesChosen(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement;
  const files = input.files ? Array.from(input.files) : [];
  // Reset so choosing the same file again re-fires `change`.
  input.value = "";
  for (const file of files) {
    try {
      await upload(file);
    } catch {
      // The upload error surfaces via `useAttachments().error`; keep going.
    }
  }
}

async function submit(): Promise<void> {
  const body = draft.value.trim();
  if (!canSend.value) {
    return;
  }
  const attachments = staged.value.map((item) => item.input);

  const payload: SendMessageInput = {
    ...(body.length > 0 ? { body } : {}),
    ...(attachments.length > 0 ? { attachments } : {}),
  };

  draft.value = "";
  typingSignalled = false;
  clear();
  try {
    await send(payload);
    emit("sent");
  } catch {
    // The failed optimistic row + `error` ref already surface the failure.
  }
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === "Enter" && !event.shiftKey) {
    event.preventDefault();
    void submit();
  }
}
</script>

<template>
  <form
    class="chatom-message-input"
    @submit.prevent="submit"
  >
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
        v-if="!disableAttachments"
        type="button"
        class="chatom-message-input__attach"
        aria-label="Attach a file"
        :disabled="uploading"
        @click="pickFiles"
      >
        📎
      </button>
      <input
        ref="fileInput"
        type="file"
        class="chatom-message-input__file"
        multiple
        hidden
        @change="onFilesChosen"
      >

      <textarea
        v-model="draft"
        class="chatom-message-input__textarea"
        data-testid="composer-input"
        :placeholder="placeholder ?? 'Write a message…'"
        rows="1"
        @input="onInput"
        @keydown="onKeydown"
      />

      <button
        type="submit"
        class="chatom-message-input__send"
        data-testid="composer-send"
        :disabled="!canSend"
      >
        Send
      </button>
    </div>

    <span
      v-if="uploading"
      class="chatom-message-input__status"
    >Uploading…</span>
    <span
      v-if="error"
      class="chatom-message-input__error"
    >Failed to send.</span>
  </form>
</template>
