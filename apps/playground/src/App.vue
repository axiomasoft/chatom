<script setup lang="ts">
/**
 * Playground app for `@axiomasoft/chatom/vue` (U4a + U4b + U4c). It runs the same in-memory
 * mock under three layouts, switchable from the topbar:
 *
 *  - **Embedded** (U4a/U4b) — the two-pane messenger: channel rail + active
 *    channel side by side.
 *  - **Widget** (U4c) — a floating `ChatLauncher` over an ordinary host page;
 *    click it to open the `PopupShell` (channel list → channel → back).
 *  - **Drawer** (U4c) — the same widget framed by the side `DrawerShell`.
 *
 * U4b shows the full chat anatomy: avatars (image + initials fallback), mention
 * highlighting (`@anna`), seeded attachments (image + file), live reactions with
 * a toggle, the hover action menu (react / edit own / delete / pin), edit-in-place
 * and the deleted-message placeholder, plus an attach-file composer. A toolbar
 * toggle flips a `provideComponents` override (a custom square "brand" avatar) to
 * demonstrate the component-override registry — it applies in every layout.
 */
import { computed, onMounted, ref, useTemplateRef, h, defineComponent } from "vue";
import type { Channel } from "@axiomasoft/chatom";
import {
  ChatProvider,
  ChatomComponents,
  ChatomWidget,
  ChannelList,
  ChannelView,
  useTheme,
  type ComponentOverrides,
} from "@axiomasoft/chatom/vue";
import { AVATARS, DISPLAY_NAMES, MENTIONS, createMockChat } from "./mock.js";
import SendTestButton from "./SendTestButton.vue";
import CounterDemo from "./CounterDemo.vue";
import PollDemo from "./PollDemo.vue";
import VoiceDemo from "./VoiceDemo.vue";
import ForumDemo from "./ForumDemo.vue";

// Top-level demo switcher: the existing chat demo vs the new mock-backed forum demo.
type Demo = "chat" | "forum";
const demo = ref<Demo>("chat");
const DEMOS: Array<{ id: Demo; label: string }> = [
  { id: "chat", label: "Chat" },
  { id: "forum", label: "Forum" },
];

type Layout = "embedded" | "widget" | "drawer";
const layout = ref<Layout>("embedded");
const LAYOUTS: Array<{ id: Layout; label: string }> = [
  { id: "embedded", label: "Embedded" },
  { id: "widget", label: "Widget" },
  { id: "drawer", label: "Drawer" },
];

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

/** The widget owns its own active-channel state; mirror the read-on-open here. */
function onWidgetOpenChannel(channel: Channel): void {
  void mock.chat.channel(channel.id).markRead();
}

function simulateIncoming(): void {
  // Drop an incoming message into the first channel so the unread badge ticks up
  // even when no channel is open in the widget.
  const target = activeChannelId.value ?? mock.db.channelIds()[0];
  if (target) {
    mock.simulateIncoming(target);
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
    <div ref="root" class="chatom pg-shell" data-testid="pg-root" :data-chatom-theme="theme">
      <header class="pg-topbar">
        <strong class="pg-brand">chatom · playground</strong>

        <!-- Top-level demo switcher (F3): Chat ↔ Forum. -->
        <div class="pg-segmented" role="group" aria-label="Demo">
          <button
            v-for="opt in DEMOS"
            :key="opt.id"
            type="button"
            class="pg-seg"
            :class="{ 'pg-seg--on': demo === opt.id }"
            :aria-pressed="demo === opt.id"
            :data-testid="`pg-demo-${opt.id}`"
            @click="demo = opt.id"
          >
            {{ opt.label }}
          </button>
        </div>

        <!-- Layout switcher (U4c): Embedded ↔ Widget ↔ Drawer (chat demo only). -->
        <div
          v-if="demo === 'chat'"
          class="pg-segmented"
          role="group"
          aria-label="Layout"
        >
          <button
            v-for="opt in LAYOUTS"
            :key="opt.id"
            type="button"
            class="pg-seg"
            :class="{ 'pg-seg--on': layout === opt.id }"
            :aria-pressed="layout === opt.id"
            :data-testid="`pg-layout-${opt.id}`"
            @click="layout = opt.id"
          >
            {{ opt.label }}
          </button>
        </div>

        <div class="pg-actions">
          <button
            v-if="demo === 'chat'"
            type="button"
            class="pg-btn"
            data-testid="pg-toggle-avatars"
            :aria-pressed="overridden"
            @click="overridden = !overridden"
          >
            {{ overridden ? "↺ Default avatars" : "★ Override avatars" }}
          </button>
          <button
            type="button"
            class="pg-btn"
            data-testid="pg-toggle-theme"
            @click="toggle"
          >
            {{ theme === "dark" ? "☀ Light" : "🌙 Dark" }}
          </button>
        </div>
      </header>

      <!-- FORUM demo (F3): the mock-backed @axiomasoft/chatom-forum/vue UI. Brings its own
           ForumProvider + poll ChatProvider; the theme toggle above still applies
           (it's driven by data-chatom-theme on the root wrapper). -->
      <ForumDemo v-if="demo === 'forum'" />

      <!-- ChatomComponents provides the override registry to the whole subtree
           (the avatar override therefore applies in every layout below). -->
      <ChatomComponents v-else :overrides="overrides">
        <!-- EMBEDDED (U4a/U4b): the two-pane messenger. -->
        <div v-if="layout === 'embedded'" class="chatom-app pg-app" data-testid="pg-embedded">
          <ChannelList :active-channel-id="activeChannelId ?? undefined" @select="onSelect" />

          <div v-if="activeChannelId" :key="activeChannelId" class="pg-main">
            <ChannelView
              :channel-id="activeChannelId"
              :name-for="nameFor"
              :avatar-for="avatarFor"
              :resolve-mention="MENTIONS"
            />
            <!-- Slice 7c: the interactive poll demo (headline) — @axiomasoft/chatom-poll/vue's
                 PollRenderer over the full vote round-trip, single + multiselect,
                 plus the render-only chatom.map card. -->
            <PollDemo :mock="mock" class="pg-counter-demo" />
            <!-- Slice 2c: the voice-message player demo — @axiomasoft/chatom-voice-message/vue's
                 VoiceMessageRenderer over the seeded chatom.voice-message message (attachments-backed). -->
            <VoiceDemo :mock="mock" class="pg-counter-demo" />
            <!-- Slice 6b: the stateful counter extension demo (playground-only). -->
            <CounterDemo :mock="mock" class="pg-counter-demo" />
          </div>

          <div v-else class="pg-empty">Select a channel to start chatting.</div>
        </div>

        <!-- WIDGET / DRAWER (U4c): an ordinary host page with a floating launcher.
             The SAME ChatomWidget powers both — only `variant` differs. -->
        <div v-else class="pg-host">
          <div class="pg-host-copy">
            <h1>Your product page</h1>
            <p>
              This is just some host-page content. The chat lives entirely in the
              floating launcher in the corner — click it to open the
              {{ layout === "drawer" ? "side drawer" : "popup" }}. The summary
              badge reflects total unread across all channels; “Simulate incoming”
              bumps it.
            </p>
            <p class="pg-host-hint">
              Open it, pick a conversation, use “Back” to return to the list, press
              <kbd>Esc</kbd> to close (focus returns to the launcher), and
              <kbd>Tab</kbd> stays trapped inside the dialog.
            </p>
          </div>

          <ChatomWidget
            :variant="layout === 'drawer' ? 'drawer' : 'popup'"
            corner="bottom-right"
            title="Messages"
            :name-for="nameFor"
            :avatar-for="avatarFor"
            :resolve-mention="MENTIONS"
            @open-channel="onWidgetOpenChannel"
          />
        </div>
      </ChatomComponents>

      <footer v-if="demo === 'chat'" class="pg-toolbar">
        <SendTestButton v-if="layout === 'embedded' && activeChannelId" :channel-id="activeChannelId" />
        <button
          type="button"
          class="pg-btn"
          data-testid="pg-simulate-incoming"
          @click="simulateIncoming"
        >
          ⬇ Simulate incoming
        </button>
        <span class="pg-hint">Hover a message for actions · click a reaction to toggle</span>
      </footer>
    </div>
  </ChatProvider>
</template>

<style>
/* App-chrome only — the chat itself is styled by @axiomasoft/chatom/vue/style.css.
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
  gap: var(--chatom-spacing-3);
  padding: var(--chatom-spacing-3) var(--chatom-spacing-4);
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
  gap: var(--chatom-spacing-2);
}

/* Layout switcher — a small segmented control. */
.pg-segmented {
  display: inline-flex;
  padding: 2px;
  gap: 2px;
  border: 1px solid var(--chatom-color-border);
  border-radius: var(--chatom-radius-md);
  background: var(--chatom-color-surface-sunken);
}

.pg-seg {
  padding: var(--chatom-spacing-1) var(--chatom-spacing-3);
  border: none;
  border-radius: var(--chatom-radius-sm);
  background: transparent;
  color: var(--chatom-color-text-muted);
  font: inherit;
  font-size: var(--chatom-font-size-sm);
  cursor: pointer;
}

.pg-seg--on {
  background: var(--chatom-color-surface);
  color: var(--chatom-color-text);
  box-shadow: var(--chatom-shadow-sm);
}

.pg-app {
  flex: 1 1 auto;
  min-height: 0;
}

/* The active channel + the Slice-6b counter demo, stacked in the main pane. */
.pg-main {
  display: flex;
  flex-direction: column;
  min-height: 0;
  flex: 1 1 auto;
}

.pg-counter-demo {
  flex: 0 0 auto;
  margin: var(--chatom-spacing-3);
}

/* The "host page" backdrop the widget floats over. */
.pg-host {
  position: relative;
  flex: 1 1 auto;
  min-height: 0;
  overflow: auto;
  padding: var(--chatom-spacing-6);
  background:
    radial-gradient(60rem 60rem at 80% -10%, var(--chatom-color-surface-hover), transparent),
    var(--chatom-color-bg);
}

.pg-host-copy {
  max-inline-size: 36rem;
}

.pg-host-copy h1 {
  margin-block: 0 var(--chatom-spacing-3);
  font-size: 1.75rem;
}

.pg-host-copy p {
  color: var(--chatom-color-text-muted);
  line-height: var(--chatom-line-height-normal);
}

.pg-host-hint {
  font-size: var(--chatom-font-size-sm);
}

.pg-host kbd {
  padding: 0.05rem 0.35rem;
  border: 1px solid var(--chatom-color-border);
  border-radius: var(--chatom-radius-sm);
  background: var(--chatom-color-surface);
  font-size: 0.85em;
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
  padding: var(--chatom-spacing-2) var(--chatom-spacing-3);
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
