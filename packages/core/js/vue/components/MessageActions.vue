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
import { computed, onScopeDispose, ref, shallowRef, watch, type Component } from "vue";
import type { StoredMessage } from "@axiomasoft/chatom";
import { useMessageActions } from "../composables/useMessageActions.js";
import { useReactions } from "../composables/useReactions.js";
import { useChatom } from "../composables/useChatom.js";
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

const channelId = computed(() => props.message.channel_id);
const messageId = computed(() => props.message.id);

const { isOwn, remove, pin, unpin } = useMessageActions(
  channelId,
  messageId,
  () => props.message.sender.id,
  () => props.message.sender.type,
);
const { toggle } = useReactions(channelId, messageId);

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
    await remove(isOwn.value ? "self" : "everyone");
  } catch (error) {
    emit("error", error);
  }
}

const chat = useChatom();
const pins = shallowRef(chat.store.snapshot().pins?.[channelId.value]);
onScopeDispose(chat.store.subscribe((next) => {
  const nextPins = next.pins?.[channelId.value];
  if (nextPins !== pins.value) pins.value = nextPins;
}));
const localPinned = ref(false);
const pinPending = ref(false);
let pinGeneration = 0;
watch([channelId, messageId, pins], ([chId, msgId], [prevChId]) => {
  if (chId !== prevChId) pins.value = chat.store.snapshot().pins?.[chId];
  pinGeneration += 1;
  localPinned.value = chat.store.snapshot().pins?.[chId]?.includes(msgId) ?? false;
  pinPending.value = false;
}, { immediate: true });
async function pinClick(): Promise<void> {
  if (pinPending.value) return;
  const generation = pinGeneration;
  const wasPinned = localPinned.value;
  pinPending.value = true;
  localPinned.value = !wasPinned;
  try {
    await (wasPinned ? unpin() : pin());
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
    aria-label="Message actions"
  >
    <div class="chatom-message-actions__react">
      <button
        type="button"
        class="chatom-message-actions__btn"
        aria-haspopup="menu"
        :aria-expanded="pickerOpen"
        aria-label="Add reaction"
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
      aria-label="Reply"
      @click="emit('reply')"
    >
      ↩
    </button>

    <button
      v-if="isOwn"
      type="button"
      class="chatom-message-actions__btn"
      aria-label="Edit message"
      @click="emit('edit')"
    >
      ✎
    </button>

    <button
      type="button"
      class="chatom-message-actions__btn"
      :aria-label="localPinned ? 'Unpin message' : 'Pin message'"
      :disabled="pinPending"
      @click="pinClick"
    >
      📌
    </button>

    <button
      type="button"
      class="chatom-message-actions__btn chatom-message-actions__btn--danger"
      aria-label="Delete message"
      @click="onDelete"
    >
      🗑
    </button>
  </div>
</template>
