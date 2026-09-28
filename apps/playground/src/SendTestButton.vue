<script setup lang="ts">
/**
 * A small demo control that sends an optimistic test message into a channel.
 * It lives in its own component so `useSendMessage` runs INSIDE the
 * `ChatProvider` subtree (the root `App` setup creates the provider, so it
 * cannot itself inject the chat).
 */
import { ref } from "vue";
import { useSendMessage } from "@axiomasoft/chatom/vue";
import { DISPLAY_NAMES, ME } from "./mock.js";

const props = defineProps<{ channelId: string }>();

const { send } = useSendMessage(() => props.channelId);
const n = ref(0);

function fire(): void {
  n.value += 1;
  void send(`Test message #${n.value} from ${DISPLAY_NAMES[ME]}`);
}
</script>

<template>
  <button type="button" class="pg-btn" data-testid="pg-send-test" @click="fire">➤ Send test</button>
</template>
