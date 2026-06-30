<script setup lang="ts">
/**
 * `MessageList` (U3, plan §3.3) — renders the channel's messages from
 * `useMessages`, keyed by id. The store keeps messages newest-first; we render
 * oldest-at-top (chat convention) by reversing for display only. A `loadMore`
 * trigger pulls the next older page; the list auto-scrolls to the bottom when
 * new messages arrive at the end.
 *
 * Customization: `#message` slot overrides a row (receives `{ message, retry }`);
 * `#load-more` and `#empty` slots cover those affordances. `retry` is re-emitted
 * so a parent can wire it to `useSendMessage().retry`.
 */
import { computed, nextTick, ref, watch } from "vue";
import type { StoredMessage } from "@chatom/client";
import { useMessages } from "../composables/useMessages.js";
import MessageItem from "./MessageItem.vue";

const props = defineProps<{
  /** The channel whose history to render. */
  channelId: string;
}>();

const emit = defineEmits<{
  /** Re-emitted from a message row when its failed-retry is invoked. */
  (event: "retry", localId: string): void;
}>();

const { messages, loading, hasMore, loadMore } = useMessages(() => props.channelId);

// Store order is newest-first; display oldest-first.
const ordered = computed<readonly StoredMessage[]>(() =>
  [...messages.value].reverse(),
);

const scroller = ref<HTMLElement | null>(null);

watch(
  () => messages.value.length,
  async () => {
    await nextTick();
    const el = scroller.value;
    if (el) {
      el.scrollTop = el.scrollHeight;
    }
  },
);
</script>

<template>
  <div ref="scroller" class="chatom-message-list">
    <div v-if="hasMore" class="chatom-message-list__load-more">
      <slot name="load-more" :load-more="loadMore" :loading="loading">
        <button type="button" :disabled="loading" @click="loadMore">
          Load older messages
        </button>
      </slot>
    </div>

    <slot v-if="ordered.length === 0 && !loading" name="empty">
      <div class="chatom-message-list__empty">No messages yet.</div>
    </slot>

    <slot
      v-for="message in ordered"
      :key="message.id"
      name="message"
      :message="message"
      :retry="(localId: string) => emit('retry', localId)"
    >
      <MessageItem :message="message" @retry="emit('retry', $event)" />
    </slot>
  </div>
</template>
