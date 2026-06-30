<script setup lang="ts">
/**
 * `ChannelView` (U3, plan §3.3) — the per-channel container. Composes the
 * `MessageList` + `TypingIndicator` + `MessageInput` for `channelId` and wires
 * the failed-message `retry` through `useSendMessage`. Typing start is driven
 * off the composer's `typing` event.
 *
 * Component-override (plan §4.1): every region is a named slot that receives the
 * data/handles it needs, so a consumer can replace the header, each message row
 * (`#message`), or the whole input without forking the container. Each slot
 * falls back to the default base component.
 */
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

const { channel } = useChannel(() => props.channelId);
const { retry } = useSendMessage(() => props.channelId);
const { start: startTyping } = useTyping(() => props.channelId);

function onRetry(localId: string): void {
  void retry(localId);
}

function onTyping(): void {
  void startTyping();
}
</script>

<template>
  <div class="chatom-channel-view">
    <slot name="header" :channel="channel">
      <header class="chatom-channel-view__header">
        {{ channel?.name ?? channelId }}
      </header>
    </slot>

    <MessageList :channel-id="channelId" @retry="onRetry">
      <template v-if="$slots.message" #message="slotProps: { message: StoredMessage; retry: (id: string) => void }">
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
