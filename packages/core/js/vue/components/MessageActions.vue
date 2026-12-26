<script setup lang="ts">
/**
 * `MessageActions` — the hover/context action menu on a message.
 *
 * Buttons: react (opens the `ReactionPicker`), reply/quote (emits `reply`), edit
 * (own only → emits `edit` so the row enters edit-in-place), pin/unpin, and
 * delete (own → `self`; otherwise a moderation delete for `everyone` — the server
 * holds the grant, the UI just issues the call and shows the error on rejection).
 *
 * Wiring goes through `useMessageActions` (edit/delete/pin) and `useReactions`
 * (react). Ownership (`isOwn`) gates "edit"; "delete" is always offered but its
 * scope differs by ownership. The picker component is resolved from the override
 * registry so a consumer can swap it globally.
 *
 * a11y: a toolbar of real `<button>`s with labels; the react popover is a menu and
 * closes on Escape / outside click.
 */
import { computed, inject, ref, watch, type Component } from "vue";
import type { StoredMessage } from "@axiomasoft/chatom";
import { useChatom } from "../composables/useChatom.js";
import { channelPins, pinsKey, useI18n } from "../keys.js";
import { usePropReactions } from "./propReactions.js";
import { resolveComponent, useComponents } from "./registry.js";
import DefaultReactionPicker from "./ReactionPicker.vue";

const props = withDefaults(
  defineProps<{
    /** The message the actions operate on. */
    message: StoredMessage;
    /** Show the reply/quote action. */
    allowReply?: boolean;
  }>(),
  { allowReply: false },
);

const emit = defineEmits<{
  /** The user asked to edit this (own) message → enter edit-in-place. */
  (event: "edit" | "reply"): void;
  /** An action failed (e.g. a forbidden delete) — surfaced to the row. */
  (event: "error", error: unknown): void;
}>();

const chat = useChatom();
const { t } = useI18n();

const isOwn = computed(() => {
  const me = chat.effectiveActor;
  return me?.id === props.message.sender.id && me.type === props.message.sender.type;
});
const { toggle } = usePropReactions(() => props.message);

const registry = useComponents();
const PickerComponent = computed<Component>(() =>
  resolveComponent(registry, "ReactionPicker", DefaultReactionPicker),
);

const pickerOpen = ref(false);

function onReact(emoji: string): void {
  pickerOpen.value = false;
  void toggle(emoji).catch((error: unknown) => { emit("error", error); });
}

async function onDelete(): Promise<void> {
  try {
    // Own message → delete for self; otherwise a moderation delete for everyone.
    await chat.channel(props.message.channel_id).deleteMessage(props.message.id, isOwn.value ? "self" : "everyone");
  } catch (error) {
    emit("error", error);
  }
}

const pins = inject(pinsKey, undefined) ?? channelPins(chat, () => props.message.channel_id);
const localPinned = ref(false);
const pinPending = ref(false);
let pinGeneration = 0;
watch([() => props.message.channel_id, () => props.message.id, pins], ([, msgId, set]) => {
  pinGeneration += 1;
  localPinned.value = set.has(msgId);
  pinPending.value = false;
}, { immediate: true });
async function pinClick(): Promise<void> {
  if (pinPending.value) return;
  const generation = pinGeneration;
  const wasPinned = localPinned.value;
  pinPending.value = true;
  localPinned.value = !wasPinned;
  try {
    const handle = chat.channel(props.message.channel_id);
    await (wasPinned ? handle.unpin(props.message.id) : handle.pin(props.message.id));
  } catch (error) {
    if (generation === pinGeneration) {
      localPinned.value = wasPinned;
      emit("error", error);
    }
  } finally {
    if (generation === pinGeneration) pinPending.value = false;
  }
}
</script>

<template>
  <div
    class="chatom-message-actions"
    role="toolbar"
    :aria-label="t('messageActions', 'Message actions')"
  >
    <div class="chatom-message-actions__react">
      <button
        type="button"
        class="chatom-message-actions__btn"
        aria-haspopup="menu"
        :aria-expanded="pickerOpen"
        :aria-label="t('addReaction', 'Add reaction')"
        @click="pickerOpen = !pickerOpen"
      >
        😊
      </button>
      <div
        v-if="pickerOpen"
        class="chatom-message-actions__picker"
        @keydown.esc="pickerOpen = false"
      >
        <component
          :is="PickerComponent"
          @pick="onReact"
          @close="pickerOpen = false"
        />
      </div>
    </div>

    <button
      v-if="allowReply"
      type="button"
      class="chatom-message-actions__btn"
      :aria-label="t('reply', 'Reply')"
      @click="emit('reply')"
    >
      ↩
    </button>

    <button
      v-if="isOwn"
      type="button"
      class="chatom-message-actions__btn"
      :aria-label="t('editMessage', 'Edit message')"
      @click="emit('edit')"
    >
      ✎
    </button>

    <button
      type="button"
      class="chatom-message-actions__btn"
      :aria-label="localPinned ? t('unpinMessage', 'Unpin message') : t('pinMessage', 'Pin message')"
      :disabled="pinPending"
      @click="pinClick"
    >
      📌
    </button>

    <button
      type="button"
      class="chatom-message-actions__btn chatom-message-actions__btn--danger"
      :aria-label="t('deleteMessage', 'Delete message')"
      @click="onDelete"
    >
      🗑
    </button>
  </div>
</template>
