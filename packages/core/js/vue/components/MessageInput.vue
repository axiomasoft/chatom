<script setup lang="ts">
/**
 * `MessageInput` — the composer.
 *
 * A textarea + submit wired to `useSendMessage`; Enter sends, Shift+Enter inserts
 * a newline. Emits `typing` on the first keystroke of a draft so a parent can
 * drive `useTyping().start`.
 *
 * Attachments: when a module registers the `chatom.attachments.input` renderer (the attachments
 * module's `attachments()` plugin), it wraps the composer row — attach button, upload and removable
 * preview chips — and reports the staged files back; on send they are folded into the
 * `send({ body, attachments })` body and cleared. A message with at least one
 * attachment can be sent with an empty body (the core allows body-or-attachment).
 * Without the module the composer is text-only.
 */
import { computed, defineComponent, h, onBeforeUnmount, ref } from "vue";
import type { MessageAttachmentInput, SendMessageInput } from "@axiomasoft/chatom";
import { useSendMessage } from "../composables/useSendMessage.js";
import { COMPOSER_FILES_SLOT, useExtensions } from "../content/nodes.js";
import { useI18n } from "../keys.js";

const props = defineProps<{
  /** The channel to send into. */
  channelId: string;
  /** Placeholder for the textarea. */
  placeholder?: string;
  /** Hide the attach-file affordance. */
  disableAttachments?: boolean;
}>();

/** Fired when the user begins typing, and again before the server typing ttl. */
const emit = defineEmits<(event: "typing" | "typing-stop" | "sent") => void>();

const { send, sending, error } = useSendMessage(() => props.channelId);
const { t } = useI18n();

/** The plain composer row used when no module fills the slot. */
const PlainRow = defineComponent({
  name: "ChatomComposerRow",
  setup: (_props, { slots }) => () => h("div", { class: "chatom-message-input__row" }, slots.default?.()),
});

const renderers = useExtensions();
const RowComponent = computed(() => (props.disableAttachments ? undefined : renderers[COMPOSER_FILES_SLOT]) ?? PlainRow);
const slotted = computed(() => RowComponent.value !== PlainRow);
/** Files count only while the module's row is shown: a hidden row's staged files are neither sent nor counted. */
const files = computed<readonly MessageAttachmentInput[]>(() => (slotted.value ? staged.value : []));
let filesRow: { clear: () => void } | null = null;

function setFilesRow(instance: unknown): void {
  filesRow = slotted.value ? (instance as { clear: () => void } | null) : null;
}
const staged = ref<readonly MessageAttachmentInput[]>([]);
const uploading = ref(false);

function onFilesChange(state: { attachments: MessageAttachmentInput[]; uploading: boolean }): void {
  staged.value = state.attachments;
  uploading.value = state.uploading;
}

const draft = ref("");
let typingSignalled = false;
let typingRefresh: ReturnType<typeof setTimeout> | undefined;
const TYPING_REFRESH_MS = 4000;

const canSend = computed(
  () =>
    !sending.value &&
    !uploading.value &&
    (draft.value.trim().length > 0 || files.value.length > 0),
);

function refreshTyping(): void {
  if (typingRefresh !== undefined) return;
  typingRefresh = setTimeout(() => {
    typingRefresh = undefined;
    if (draft.value.trim().length === 0) {
      return;
    }
    emit("typing");
    refreshTyping();
  }, TYPING_REFRESH_MS);
}

function stopTypingSignal(): void {
  if (typingRefresh !== undefined) {
    clearTimeout(typingRefresh);
    typingRefresh = undefined;
  }
  if (!typingSignalled) {
    return;
  }
  typingSignalled = false;
  emit("typing-stop");
}

function onInput(): void {
  if (draft.value.trim().length > 0) {
    if (!typingSignalled) {
      typingSignalled = true;
      emit("typing");
    }
    refreshTyping();
    return;
  }
  stopTypingSignal();
}

onBeforeUnmount(stopTypingSignal);

async function submit(): Promise<void> {
  const body = draft.value.trim();
  if (!canSend.value) {
    return;
  }
  const attachments = [...files.value];

  const payload: SendMessageInput = {
    ...(body.length > 0 ? { body } : {}),
    ...(attachments.length > 0 ? { attachments } : {}),
  };

  draft.value = "";
  stopTypingSignal();
  filesRow?.clear();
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
    <component
      :is="RowComponent"
      :ref="setFilesRow"
      v-bind="slotted ? { channelId, onChange: onFilesChange } : {}"
    >
      <textarea
        v-model="draft"
        class="chatom-message-input__textarea"
        data-testid="composer-input"
        :placeholder="placeholder ?? t('writeMessage', 'Write a message…')"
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
        {{ t("send", "Send") }}
      </button>
    </component>

    <span
      v-if="uploading"
      class="chatom-message-input__status"
    >{{ t("uploading", "Uploading…") }}</span>
    <span
      v-if="error"
      class="chatom-message-input__error"
    >{{ t("failedSend", "Failed to send.") }}</span>
  </form>
</template>
