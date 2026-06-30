<script setup lang="ts">
/**
 * `MessageItem` (U3, plan §3.3) — one message row: author, body, time, an
 * optimistic `pending`/`failed` indicator and a compact reaction summary.
 * Headless-leaning markup with `chatom-*` hooks; override pieces via slots.
 *
 * The `failed` state exposes a `retry` affordance: the row emits `retry` with
 * the message's local id (the parent — usually `MessageList`/`ChannelView` —
 * wires it to `useSendMessage().retry`).
 */
import { computed } from "vue";
import type { StoredMessage } from "@chatom/client";

const props = defineProps<{
  /** The message to render (may carry optimistic `_local` state). */
  message: StoredMessage;
}>();

const emit = defineEmits<{
  /** Fired with the local id when a failed message's retry is invoked. */
  (event: "retry", localId: string): void;
}>();

const status = computed(() => props.message._local?.status);
const reactions = computed(() =>
  Object.entries(props.message.reaction_summary ?? {}),
);
</script>

<template>
  <div
    class="chatom-message"
    :class="{
      'chatom-message--pending': status === 'pending',
      'chatom-message--failed': status === 'failed',
    }"
    :data-message-id="message.id"
  >
    <slot name="author" :message="message">
      <span class="chatom-message__author">{{ message.sender_id }}</span>
    </slot>

    <slot name="body" :message="message">
      <span class="chatom-message__body">{{ message.body }}</span>
    </slot>

    <slot name="meta" :message="message">
      <time v-if="message.created_at" class="chatom-message__time">
        {{ message.created_at }}
      </time>
    </slot>

    <span v-if="status === 'pending'" class="chatom-message__indicator">…</span>
    <button
      v-else-if="status === 'failed'"
      type="button"
      class="chatom-message__retry"
      @click="emit('retry', message.id)"
    >
      Retry
    </button>

    <ul v-if="reactions.length > 0" class="chatom-message__reactions">
      <li
        v-for="[emoji, count] in reactions"
        :key="emoji"
        class="chatom-message__reaction"
      >
        {{ emoji }} {{ count }}
      </li>
    </ul>
  </div>
</template>
