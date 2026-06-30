<script setup lang="ts">
/**
 * `ChannelView` (U3, plan §3.3; styled in U4a, plan §4.4) — the per-channel
 * container. Composes the header + `MessageList` + `TypingIndicator` +
 * `MessageInput` for `channelId` and wires the failed-message `retry` through
 * `useSendMessage`. Typing start is driven off the composer's `typing` event.
 *
 * U4a gives the header an avatar + member-count subtitle and forwards the
 * display flags (`own`/`grouped`) through the `#message` slot, without changing
 * the override surface.
 *
 * Component-override (plan §4.1): every region is a named slot that receives the
 * data/handles it needs, so a consumer can replace the header, each message row
 * (`#message`), or the whole input without forking the container. Each slot
 * falls back to the default base component.
 */
import { computed } from "vue";
import type { StoredMessage } from "@chatom/client";
import { useChannel } from "../composables/useChannel.js";
import { useSendMessage } from "../composables/useSendMessage.js";
import { useTyping } from "../composables/useTyping.js";
import MessageList from "./MessageList.vue";
import MessageInput from "./MessageInput.vue";
import TypingIndicator from "./TypingIndicator.vue";

const props = defineProps<{
  /** The channel to render. */
  channelId: string;
}>();

const { channel, members } = useChannel(() => props.channelId);
const { retry } = useSendMessage(() => props.channelId);
const { start: startTyping } = useTyping(() => props.channelId);

const title = computed(() => channel.value?.name ?? props.channelId);
const initial = computed(() => (title.value ?? "?").trim().charAt(0) || "?");
const memberCount = computed(
  () => channel.value?.member_count ?? members.value.length,
);

function onRetry(localId: string): void {
  void retry(localId);
}

function onTyping(): void {
  void startTyping();
}
</script>

<template>
  <div class="chatom-channel-view">
    <slot name="header" :channel="channel" :title="title">
      <header class="chatom-channel-view__header">
        <span class="chatom-avatar" aria-hidden="true">{{ initial }}</span>
        <span class="chatom-channel-view__header-text">
          <span class="chatom-channel-view__title">{{ title }}</span>
          <span v-if="memberCount" class="chatom-channel-view__subtitle">
            {{ memberCount }} {{ memberCount === 1 ? "member" : "members" }}
          </span>
        </span>
      </header>
    </slot>

    <MessageList :channel-id="channelId" @retry="onRetry">
      <template
        v-if="$slots.message"
        #message="slotProps: {
          message: StoredMessage;
          own: boolean;
          grouped: boolean;
          retry: (id: string) => void;
        }"
      >
        <slot name="message" v-bind="slotProps" />
      </template>
    </MessageList>

    <slot name="typing" :channel-id="channelId">
      <TypingIndicator :channel-id="channelId" />
    </slot>

    <slot name="input" :channel-id="channelId" :on-typing="onTyping">
      <MessageInput :channel-id="channelId" @typing="onTyping" />
    </slot>
  </div>
</template>
