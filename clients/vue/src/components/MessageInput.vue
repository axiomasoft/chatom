<script setup lang="ts">
/**
 * `MessageInput` (U3, plan §3.3) — the composer. A textarea + submit wired to
 * `useSendMessage`; Enter sends, Shift+Enter inserts a newline. Emits `typing`
 * on the first keystroke of a draft so a parent can drive `useTyping().start`.
 * Headless-leaning markup with `chatom-*` hooks.
 */
import { ref } from "vue";
import { useSendMessage } from "../composables/useSendMessage.js";

const props = defineProps<{
  /** The channel to send into. */
  channelId: string;
  /** Placeholder for the textarea. */
  placeholder?: string;
}>();

const emit = defineEmits<{
  /** Fired when the user begins typing a non-empty draft. */
  (event: "typing"): void;
  /** Fired after a message is successfully sent. */
  (event: "sent"): void;
}>();

const { send, sending, error } = useSendMessage(() => props.channelId);

const draft = ref("");
let typingSignalled = false;

function onInput(): void {
  if (!typingSignalled && draft.value.trim().length > 0) {
    typingSignalled = true;
    emit("typing");
  }
  if (draft.value.trim().length === 0) {
    typingSignalled = false;
  }
}

async function submit(): Promise<void> {
  const body = draft.value.trim();
  if (body.length === 0 || sending.value) {
    return;
  }
  draft.value = "";
  typingSignalled = false;
  try {
    await send(body);
    emit("sent");
  } catch {
    // The failed optimistic row + `error` ref already surface the failure;
    // swallow so an unhandled rejection does not escape the handler.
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
  <form class="chatom-message-input" @submit.prevent="submit">
    <textarea
      v-model="draft"
      class="chatom-message-input__textarea"
      :placeholder="placeholder ?? 'Write a message…'"
      rows="1"
      @input="onInput"
      @keydown="onKeydown"
    />
    <button
      type="submit"
      class="chatom-message-input__send"
      :disabled="sending || draft.trim().length === 0"
    >
      Send
    </button>
    <span v-if="error" class="chatom-message-input__error">Failed to send.</span>
  </form>
</template>
