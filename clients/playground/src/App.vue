<script setup lang="ts">
/**
 * Playground app for `@chatom/vue` (U4a). A two-pane messenger over the in-memory
 * mock: channel rail on the left, the active channel on the right, and a toolbar
 * to flip light/dark, send a test message (optimistic), and simulate an incoming
 * peer message (live realtime via the FakeTransport).
 */
import { onMounted, ref, useTemplateRef } from "vue";
import type { Channel, StoredMessage } from "@chatom/client";
import {
  ChatProvider,
  ChannelList,
  ChannelView,
  MessageItem,
  useTheme,
} from "@chatom/vue";
import { createMockChat, DISPLAY_NAMES } from "./mock.js";
import SendTestButton from "./SendTestButton.vue";

const mock = createMockChat();
mock.preloadRosters();

const activeChannelId = ref<string | null>(null);

// Runtime light/dark — reflected onto the root wrapper element only, so the
// page chrome around the chat is unaffected.
const root = useTemplateRef<HTMLElement>("root");
const { theme, toggle } = useTheme({ target: root });

function onSelect(channel: Channel): void {
  activeChannelId.value = channel.id;
  // Opening a channel clears its unread (mock POST /read → zeroed roster).
  void mock.chat.channel(channel.id).markRead();
}

function authorName(message: StoredMessage): string {
  return DISPLAY_NAMES[message.sender_id] ?? message.sender_id;
}

function simulateIncoming(): void {
  if (activeChannelId.value) {
    mock.simulateIncoming(activeChannelId.value);
  }
}

onMounted(() => {
  // Open the first channel so the demo shows a populated conversation at once.
  const first = mock.db.channelIds()[0];
  if (first) {
    onSelect(mock.db.row(first)!.channel);
  }
});
</script>

<template>
  <ChatProvider :chat="mock.chat">
    <div ref="root" class="chatom pg-shell" :data-chatom-theme="theme">
      <header class="pg-topbar">
        <strong class="pg-brand">chatom · playground</strong>
        <div class="pg-actions">
          <button type="button" class="pg-btn" @click="toggle">
            {{ theme === "dark" ? "☀ Light" : "🌙 Dark" }}
          </button>
        </div>
      </header>

      <div class="chatom-app pg-app">
        <ChannelList :active-channel-id="activeChannelId ?? undefined" @select="onSelect" />

        <ChannelView v-if="activeChannelId" :key="activeChannelId" :channel-id="activeChannelId">
          <template #message="{ message, own, grouped, retry }">
            <MessageItem
              :message="message"
              :own="own"
              :grouped="grouped"
              :author-name="authorName(message)"
              @retry="retry"
            />
          </template>
        </ChannelView>

        <div v-else class="pg-empty">Select a channel to start chatting.</div>
      </div>

      <footer v-if="activeChannelId" class="pg-toolbar">
        <SendTestButton :channel-id="activeChannelId" />
        <button type="button" class="pg-btn" @click="simulateIncoming">
          ⬇ Simulate incoming
        </button>
      </footer>
    </div>
  </ChatProvider>
</template>

<style>
/* App-chrome only — the chat itself is styled by @chatom/vue/style.css.
   These pg-* rules consume the same tokens so the chrome tracks the theme. */
html,
body,
#app {
  height: 100%;
  margin: 0;
}

.pg-shell {
  display: flex;
  flex-direction: column;
  height: 100vh;
  background: var(--chatom-color-bg);
  color: var(--chatom-color-text);
  font-family: var(--chatom-font-sans);
}

.pg-topbar,
.pg-toolbar {
  flex: 0 0 auto;
  display: flex;
  align-items: center;
  gap: var(--chatom-space-3);
  padding: var(--chatom-space-3) var(--chatom-space-4);
  background: var(--chatom-color-surface);
  border-bottom: 1px solid var(--chatom-color-divider);
}

.pg-toolbar {
  border-bottom: none;
  border-top: 1px solid var(--chatom-color-divider);
}

.pg-brand {
  font-size: var(--chatom-font-size-md);
}

.pg-actions {
  margin-left: auto;
}

.pg-app {
  flex: 1 1 auto;
  min-height: 0;
}

.pg-empty {
  flex: 1 1 auto;
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--chatom-color-text-muted);
}

.pg-btn {
  padding: var(--chatom-space-2) var(--chatom-space-3);
  border: 1px solid var(--chatom-color-border);
  border-radius: var(--chatom-radius-md);
  background: var(--chatom-color-surface);
  color: var(--chatom-color-text);
  font: inherit;
  font-size: var(--chatom-font-size-sm);
  cursor: pointer;
}

.pg-btn:hover {
  background: var(--chatom-color-surface-hover);
}
</style>
