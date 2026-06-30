<script setup lang="ts">
/**
 * Playground app for `@chatom/vue` (U4a + U4b). A two-pane messenger over the
 * in-memory mock: channel rail on the left, the active channel on the right.
 *
 * U4b shows the full chat anatomy: avatars (image + initials fallback), mention
 * highlighting (`@anna`), seeded attachments (image + file), live reactions with
 * a toggle, the hover action menu (react / edit own / delete / pin), edit-in-place
 * and the deleted-message placeholder, plus an attach-file composer. A toolbar
 * toggle flips a `provideComponents` override (a custom square "brand" avatar) to
 * demonstrate the component-override registry.
 */
import { computed, onMounted, ref, useTemplateRef, h, defineComponent } from "vue";
import type { Channel } from "@chatom/client";
import {
  ChatProvider,
  ChatomComponents,
  ChannelList,
  ChannelView,
  useTheme,
  type ComponentOverrides,
} from "@chatom/vue";
import { AVATARS, DISPLAY_NAMES, MENTIONS, createMockChat } from "./mock.js";
import SendTestButton from "./SendTestButton.vue";

const mock = createMockChat();
mock.preloadRosters();

const activeChannelId = ref<string | null>(null);

// Runtime light/dark — reflected onto the root wrapper element only, so the
// page chrome around the chat is unaffected.
const root = useTemplateRef<HTMLElement>("root");
const { theme, toggle } = useTheme({ target: root });

// Author id → display name / avatar url for message rows + the channel header.
function nameFor(userId: string): string {
  return DISPLAY_NAMES[userId] ?? userId;
}
function avatarFor(userId: string): string | null {
  return AVATARS[userId] ?? null;
}

// -- component-override demo: a custom square "brand" avatar -------------------
const BrandAvatar = defineComponent({
  name: "BrandAvatar",
  props: {
    id: { type: String, default: "" },
    name: { type: String, default: "" },
    src: { type: String, default: null },
    size: { type: String, default: "md" },
  },
  setup(props) {
    return () =>
      h(
        "span",
        {
          class: "brand-avatar",
          "data-size": props.size,
          title: props.name,
        },
        (props.name || props.id).trim().charAt(0).toUpperCase() || "?",
      );
  },
});

const overridden = ref(false);
const overrides = computed<ComponentOverrides>(() =>
  overridden.value ? { Avatar: BrandAvatar } : {},
);

function onSelect(channel: Channel): void {
  activeChannelId.value = channel.id;
  // Opening a channel clears its unread (mock POST /read → zeroed roster).
  void mock.chat.channel(channel.id).markRead();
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
          <button type="button" class="pg-btn" @click="overridden = !overridden">
            {{ overridden ? "↺ Default avatars" : "★ Override avatars" }}
          </button>
          <button type="button" class="pg-btn" @click="toggle">
            {{ theme === "dark" ? "☀ Light" : "🌙 Dark" }}
          </button>
        </div>
      </header>

      <!-- ChatomComponents provides the override registry to the whole subtree. -->
      <ChatomComponents :overrides="overrides">
        <div class="chatom-app pg-app">
          <ChannelList :active-channel-id="activeChannelId ?? undefined" @select="onSelect" />

          <ChannelView
            v-if="activeChannelId"
            :key="activeChannelId"
            :channel-id="activeChannelId"
            :name-for="nameFor"
            :avatar-for="avatarFor"
            :resolve-mention="MENTIONS"
          />

          <div v-else class="pg-empty">Select a channel to start chatting.</div>
        </div>
      </ChatomComponents>

      <footer v-if="activeChannelId" class="pg-toolbar">
        <SendTestButton :channel-id="activeChannelId" />
        <button type="button" class="pg-btn" @click="simulateIncoming">
          ⬇ Simulate incoming
        </button>
        <span class="pg-hint">Hover a message for actions · click a reaction to toggle</span>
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
  display: flex;
  gap: var(--chatom-space-2);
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

.pg-hint {
  margin-left: auto;
  color: var(--chatom-color-text-subtle);
  font-size: var(--chatom-font-size-xs);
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

/* The custom "brand" avatar the override demo swaps in — a square chip. */
.brand-avatar {
  flex: 0 0 auto;
  inline-size: 2.25rem;
  block-size: 2.25rem;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border-radius: var(--chatom-radius-sm);
  background: var(--chatom-color-primary);
  color: var(--chatom-color-on-primary);
  font-weight: var(--chatom-font-weight-semibold);
}

.brand-avatar[data-size="sm"] {
  inline-size: 1.75rem;
  block-size: 1.75rem;
  font-size: var(--chatom-font-size-xs);
}
</style>
