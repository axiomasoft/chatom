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
import { computed, defineComponent, h, onBeforeUnmount, ref, shallowRef, toRaw, watch } from "vue";
import { defaultClientMessageId, type Message, type MessageAttachmentInput, type SendMessageInput } from "@axiomasoft/chatom";
import { useChatom } from "../composables/useChatom.js";
import { provideComposerStaging } from "../composables/composerStaging.js";
import { hasComposerReceipt, trackComposerReceipt } from "../composables/composerDraftReceipts.js";
import {
  clearComposerDraft, createComposerDraft, type ComposerBeforeSend, type ComposerDraftAdapter, type ComposerDraftState, type ComposerSendAttempt,
} from "../composables/useComposerDraft.js";
import { useSendMessage } from "../composables/useSendMessage.js";
import { COMPOSER_FILES_SLOT, useExtensions } from "../content/nodes.js";

const props = defineProps<{
  /** The channel to send into. */
  channelId: string;
  /** Placeholder for the textarea. */
  placeholder?: string;
  /** Hide the attach-file affordance. */
  disableAttachments?: boolean;
  draftAdapter?: ComposerDraftAdapter | undefined;
  beforeSend?: ComposerBeforeSend | undefined;
}>();

/** Fired when the user begins typing, and again before the server typing ttl. */
const emit = defineEmits<{
  typing: [];
  "typing-stop": [];
  sent: [];
  "draft-state": [state: ComposerDraftState];
}>();

const { send, sending, error } = useSendMessage(() => props.channelId);
const chat = useChatom();
const managed = computed(() => Boolean(props.draftAdapter ?? props.beforeSend));
const staging = provideComposerStaging(chat, () => props.channelId, () => props.draftAdapter, () => managed.value);
const composer = createComposerDraft(() => props.channelId, () => props.draftAdapter, staging);
const local = ref("");
const draft = computed({
  get: () => managed.value ? composer.text.value : local.value,
  set: (value: string) => {
    if (managed.value) composer.text.value = value;
    else local.value = value;
  },
});
const { state: draftState, resolveConflict } = composer;

watch(draftState, (state) => {
  if (props.draftAdapter) emit("draft-state", state);
}, { immediate: true });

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
interface FilesRow {
  clear: () => void;
  clearCaptured?: (attachments: readonly MessageAttachmentInput[]) => void;
}
let filesRow: FilesRow | null = null;

function setFilesRow(instance: unknown): void {
  filesRow = slotted.value ? (instance as FilesRow | null) : null;
}
const staged = shallowRef<readonly MessageAttachmentInput[]>([]);
const uploading = ref(false);
const fileVersion = ref(0);
const rowGeneration = ref(0);
const preparation = shallowRef<AbortController>();
const preparingFailed = ref(false);
const dispatching = ref(false);
const dispatchFailed = ref(false);
const revoked = ref(false);

function onFilesChange(state: { attachments: MessageAttachmentInput[]; uploading: boolean }): void {
  if (staged.value !== state.attachments) fileVersion.value += 1;
  staged.value = state.attachments;
  uploading.value = state.uploading;
}

let typingSignalled = false;
let typingRefresh: ReturnType<typeof setTimeout> | undefined;
const TYPING_REFRESH_MS = 4000;

const canSend = computed(
  () =>
    !sending.value &&
    !uploading.value &&
    !composer.preparing.value &&
    !preparation.value &&
    !dispatching.value &&
    !revoked.value &&
    draftState.value.kind !== "conflict" &&
    ((managed.value ? composer.remainingFiles(files.value).length : files.value.length) > 0 || (draft.value.trim().length > 0 && (!managed.value || !composer.textWasSent.value))),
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
  if (!revoked.value && draft.value.trim().length > 0) {
    if (!typingSignalled) {
      typingSignalled = true;
      emit("typing");
    }
    refreshTyping();
    return;
  }
  stopTypingSignal();
}

watch(draft, (value) => {
  if (value.trim() === "") stopTypingSignal();
});

watch(staging, (scope, previous, onCleanup) => {
  const signal = scope?.signal;
  if (scope || previous) {
    staged.value = [];
    uploading.value = false;
    rowGeneration.value += 1;
  }
  revoked.value = signal?.aborted ?? false;
  const revoke = () => {
    revoked.value = true;
    preparation.value?.abort();
    stopTypingSignal();
  };
  signal?.addEventListener("abort", revoke, { once: true });
  onCleanup(() => {
    signal?.removeEventListener("abort", revoke);
    preparation.value?.abort();
    preparation.value = undefined;
    preparingFailed.value = false;
    dispatching.value = false;
    dispatchFailed.value = false;
    stopTypingSignal();
  });
}, { immediate: true, flush: "sync" });

onBeforeUnmount(stopTypingSignal);

function freezeJson(value: unknown): void {
  if (value !== null && typeof value === "object") {
    for (const child of Object.values(value)) freezeJson(child);
    Object.freeze(value);
  }
}

async function submitManaged(): Promise<void> {
  const channelId = props.channelId;
  const adapter = toRaw(props.draftAdapter);
  const hook = props.beforeSend;
  const signal = staging.value?.signal;
  if (!signal || signal.aborted) return;
  const capture = composer.capture();
  const version = { textVersion: composer.version.value, fileVersion: fileVersion.value };
  const capturedRow = filesRow;
  const controller = new AbortController();
  const claim = capture.claim(files.value, controller.signal);
  if (!claim) return;
  const payload = buildPayload(claim.body, claim.attachments);
  const active = () => !controller.signal.aborted && capture.isCurrent() && !signal.aborted;
  preparation.value = controller;
  preparingFailed.value = false;
  dispatchFailed.value = false;
  let dispatched = false;

  try {
    const input = {
      ...JSON.parse(JSON.stringify(payload)) as SendMessageInput,
      client_message_id: (chat.idFactory ?? defaultClientMessageId)(),
    };
    freezeJson(input);
    const flushed = claim.includesDraft ? await capture.flush() : { kind: "saved", snapshot: null } as const;
    if (!active() || !claim.owns() || flushed.kind === "aborted" || flushed.kind === "conflict") return;
    const snapshot = flushed.kind === "saved" ? flushed.snapshot : null;
    const alreadyDispatched = () => snapshot && hasComposerReceipt(signal, channelId, snapshot.revision);
    if (alreadyDispatched()) return;
    if (hook) {
      await hook(Object.freeze({
        channelId,
        input: input as ComposerSendAttempt["input"],
        snapshot,
        signal: controller.signal,
      }));
    }
    if (!active() || !claim.owns() || alreadyDispatched()) return;

    const pending = chat.channel(channelId).send(input);
    dispatched = true;
    dispatching.value = true;
    claim.consume();
    if (adapter && snapshot) {
      trackComposerReceipt(chat, signal, channelId, pending, (authorized) => {
        void clearComposerDraft(adapter, snapshot, authorized);
      }, snapshot.revision);
    } else if (claim.includesDraft && flushed.kind === "saved") {
      trackComposerReceipt(chat, signal, channelId, pending, () => { capture.clearLocal(); });
    }
    if (capturedRow?.clearCaptured) capturedRow.clearCaptured(claim.attachments);
    else if (filesRow === capturedRow && fileVersion.value === version.fileVersion) capturedRow?.clear();
    claim.release();
    if (composer.version.value === version.textVersion) stopTypingSignal();
    preparation.value = undefined;

    const message = await pending.result as Message | undefined;
    if (active() && message?.id && message.channel_id === channelId &&
      (!message.client_message_id || message.client_message_id === input.client_message_id)) {
      emit("sent");
    }
  } catch {
    if (active()) {
      if (dispatched) dispatchFailed.value = true;
      else preparingFailed.value = true;
    }
  } finally {
    claim.release();
    if (preparation.value === controller) preparation.value = undefined;
    if (dispatched && active()) dispatching.value = false;
  }
}

function buildPayload(body: string, attachments: MessageAttachmentInput[]): SendMessageInput {
  return {
    ...(body.length > 0 ? { body } : {}),
    ...(attachments.length > 0 ? { attachments } : {}),
  };
}

async function submit(): Promise<void> {
  if (!canSend.value) return;
  if (managed.value) {
    await submitManaged();
    return;
  }

  const payload = buildPayload(draft.value.trim(), [...files.value]);
  draft.value = "";
  stopTypingSignal();
  filesRow?.clear();
  try {
    await send(payload);
    emit("sent");
  } catch {
    // The failed optimistic row and send error already surface the failure.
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
      :key="rowGeneration"
      :ref="setFilesRow"
      v-bind="slotted ? { channelId, onChange: onFilesChange } : {}"
    >
      <textarea
        v-model="draft"
        class="chatom-message-input__textarea"
        data-testid="composer-input"
        :placeholder="placeholder ?? 'Write a message…'"
        :disabled="revoked"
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
    </component>

    <span
      v-if="uploading"
      class="chatom-message-input__status"
    >Uploading…</span>
    <span
      v-if="error || dispatchFailed"
      class="chatom-message-input__error"
    >Failed to send.</span>
    <span
      v-if="preparingFailed"
      class="chatom-message-input__error"
      role="status"
    >Could not prepare the message. Try again.</span>

    <template v-if="draftAdapter">
      <div v-if="$slots['draft-status']">
        <slot
          name="draft-status"
          :state="draftState"
          :resolve-conflict="resolveConflict"
        />
      </div>
      <div
        v-else-if="draftState.kind === 'conflict'"
        class="chatom-message-input__status"
      >
        <p role="status">
          The saved draft changed in another window.
        </p>
        <p v-if="draftState.current">
          {{ draftState.current.text }}
        </p>
        <button
          type="button"
          @click="resolveConflict('use-current')"
        >
          Load saved draft
        </button>
        <button
          type="button"
          @click="resolveConflict('keep-local')"
        >
          Keep my draft
        </button>
      </div>
      <span
        v-else-if="draftState.kind === 'error'"
        class="chatom-message-input__error"
        role="status"
      >Could not save your draft.</span>
    </template>
  </form>
</template>
