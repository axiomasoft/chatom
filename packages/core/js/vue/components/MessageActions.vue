<script setup lang="ts">
/**
 * `MessageActions` (U4b, plan §1) — the hover/context action menu on a message.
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
import { computed, ref, type Component } from "vue";
import type { StoredMessage } from "@axiomasoft/chatom";
import { useMessageActions } from "../composables/useMessageActions.js";
import { useReactions } from "../composables/useReactions.js";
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
  (event: "edit"): void;
  /** The user asked to reply to / quote this message. */
  (event: "reply"): void;
  /** An action failed (e.g. a forbidden delete) — surfaced to the row. */
  (event: "error", error: unknown): void;
}>();

const channelId = computed(() => props.message.channel_id);
const messageId = computed(() => props.message.id);

const { isOwn, remove, pin, unpin } = useMessageActions(
  channelId,
  messageId,
  () => props.message.sender.id,
);
const { toggle } = useReactions(channelId, messageId);

const registry = useComponents();
const PickerComponent = computed<Component>(() =>
  resolveComponent(registry, "ReactionPicker", DefaultReactionPicker),
);

const pickerOpen = ref(false);

function onReact(emoji: string): void {
  pickerOpen.value = false;
  void toggle(emoji).catch((error: unknown) => emit("error", error));
}

async function onDelete(): Promise<void> {
  try {
    // Own message → delete for self; otherwise a moderation delete for everyone.
    await remove(isOwn.value ? "self" : "everyone");
  } catch (error) {
    emit("error", error);
  }
}

// Whether this message is currently pinned is view state the core does not put
// on the message; we keep a local toggle so the button label flips immediately
// and issue the matching pin/unpin call.
const localPinned = ref(false);
async function pinClick(): Promise<void> {
  const wasPinned = localPinned.value;
  localPinned.value = !wasPinned;
  try {
    await (wasPinned ? unpin() : pin());
  } catch (error) {
    localPinned.value = wasPinned; // revert on failure
    emit("error", error);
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
