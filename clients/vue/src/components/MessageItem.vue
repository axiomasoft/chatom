<script setup lang="ts">
/**
 * `MessageItem` (U3, plan §3.3; styled in U4a, plan §4.4) — one message row.
 *
 * Renders an avatar gutter, author label, bubble (body + meta), an optimistic
 * `pending`/`failed` indicator and a compact reaction summary. The row aligns
 * right for the acting user's own messages (`own`) and left otherwise, and
 * collapses the avatar + author when `grouped` (the previous row had the same
 * author) so consecutive messages read as a cluster.
 *
 * Styling lives in `@chatom/vue/style.css` over the `chatom-*` hooks; markup is
 * still override-friendly — every region is a named slot (`#avatar`, `#author`,
 * `#body`, `#meta`). The `failed` state emits `retry` with the local id so the
 * parent can wire it to `useSendMessage().retry`.
 */
import { computed } from "vue";
import type { StoredMessage } from "@chatom/client";

const props = withDefaults(
  defineProps<{
    /** The message to render (may carry optimistic `_local` state). */
    message: StoredMessage;
    /** True when this message was sent by the acting user (aligns right). */
    own?: boolean;
    /** True when the previous row shares this author (tightens the cluster). */
    grouped?: boolean;
    /** Display name for the author; falls back to the sender id. */
    authorName?: string;
  }>(),
  { own: false, grouped: false },
);

const emit = defineEmits<{
  /** Fired with the local id when a failed message's retry is invoked. */
  (event: "retry", localId: string): void;
}>();

const status = computed(() => props.message._local?.status);
const reactions = computed(() =>
  Object.entries(props.message.reaction_summary ?? {}),
);

const displayName = computed(
  () => props.authorName ?? props.message.sender_id,
);
const initial = computed(() =>
  (displayName.value ?? "?").trim().charAt(0) || "?",
);

/** `HH:MM` from an ISO timestamp; empty when unparseable/absent. */
const time = computed(() => {
  const iso = props.message.created_at;
  if (!iso) {
    return "";
  }
  const ms = Date.parse(iso);
  if (Number.isNaN(ms)) {
    return "";
  }
  return new Date(ms).toLocaleTimeString([], {
    hour: "2-digit",
    minute: "2-digit",
  });
});
</script>

<template>
  <div
    class="chatom-message"
    :class="{
      'chatom-message--own': own,
      'chatom-message--grouped': grouped,
      'chatom-message--pending': status === 'pending',
      'chatom-message--failed': status === 'failed',
    }"
    :data-message-id="message.id"
  >
    <div class="chatom-message__avatar-slot">
      <slot v-if="!grouped" name="avatar" :message="message" :name="displayName">
        <span class="chatom-avatar chatom-avatar--sm" aria-hidden="true">
          {{ initial }}
        </span>
      </slot>
    </div>

    <div class="chatom-message__content">
      <slot v-if="!grouped && !own" name="author" :message="message" :name="displayName">
        <span class="chatom-message__author">{{ displayName }}</span>
      </slot>

      <div class="chatom-message__bubble">
        <slot name="body" :message="message">
          <span class="chatom-message__body">{{ message.body }}</span>
        </slot>
      </div>

      <slot name="meta" :message="message" :time="time">
        <div class="chatom-message__meta">
          <time
            v-if="time"
            class="chatom-message__time"
            :datetime="message.created_at ?? undefined"
          >
            {{ time }}
          </time>
          <span v-if="message.edited_at" class="chatom-message__edited">edited</span>
          <span
            v-if="status === 'pending'"
            class="chatom-message__indicator"
            aria-label="Sending"
          >…</span>
          <button
            v-else-if="status === 'failed'"
            type="button"
            class="chatom-message__retry"
            @click="emit('retry', message.id)"
          >
            Retry
          </button>
        </div>
      </slot>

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
  </div>
</template>
