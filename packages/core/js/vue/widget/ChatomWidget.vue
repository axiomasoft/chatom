<script setup lang="ts">
/**
 * `ChatomWidget` — the one component a consumer drops in to get
 * the embeddable chat: a floating `ChatLauncher` + the chosen Shell wrapping a
 * shared `ChatWindow`. It OWNS the widget's interaction state (open / active
 * channel) and the summary-unread wiring, and threads everything else through.
 *
 * Shell variants (`variant`): `popup` (default, anchored popover), `drawer`
 * (side sheet) and `page` (full-page container). The SAME `ChatWindow` renders
 * inside each — only the frame changes — which keeps framing separate from content.
 *
 * Context: it provides the chat (`provideChatom`) when given a `:chat`, so it is
 * self-contained; if a `<ChatProvider>` / `ChatomPlugin` already provides one, a
 * consumer can omit `:chat` and the widget reuses it. Component overrides
 * (component-override registry) provided above the widget pass straight through to the window's
 * list/view, so a host re-skin applies in the widget too.
 *
 * a11y: the launcher controls the dialog (`aria-controls`/`aria-expanded`); the
 * window owns the focus trap + Esc-to-close; the widget returns focus to the
 * launcher on close (the window unmounts, so restoration belongs here).
 */
import { computed, inject, provide, ref } from "vue";
import type { ActorRef, Channel, ChatomChat } from "@axiomasoft/chatom";
import { chatomKey, provideI18n } from "../keys.js";
import { useSelector } from "../reactivity.js";
import type { MentionResolver } from "../components/mentions.js";
import ChatLauncher from "./ChatLauncher.vue";
import ChatWindow from "./ChatWindow.vue";
import PopupShell from "./PopupShell.vue";
import DrawerShell from "./DrawerShell.vue";
import PageShell from "./PageShell.vue";

/** Process-stable dialog id counter — no `useId` (keeps the Vue 3.3 peer floor). */
let widgetSeq = 0;

const props = withDefaults(
  defineProps<{
    /**
     * The headless chat facade. Provided to the subtree when present; omit it to
     * reuse a `ChatProvider`/`ChatomPlugin` already in scope.
     */
    chat?: ChatomChat | undefined;
    /** Which Shell frames the window. */
    variant?: "popup" | "drawer" | "page" | undefined;
    /** Launcher/popup corner (popup + launcher share it). */
    corner?:
      "bottom-right" | "bottom-left" | "top-right" | "top-left" | undefined;
    /** Drawer edge (drawer variant only). */
    side?: "right" | "left" | undefined;
    /** Window heading / dialog accessible name. */
    title?: string | undefined;
    /** Launcher accessible label. */
    launcherLabel?: string | undefined;
    /** Start opened (e.g. a dedicated /chat page with `variant="page"`). */
    defaultOpen?: boolean | undefined;
    /** Author id → display name. */
    nameFor?: ((userId: string, actor: ActorRef) => string | undefined) | undefined;
    /** Author id → avatar url. */
    avatarFor?: ((userId: string, actor: ActorRef) => string | null | undefined) | undefined;
    /** `@mention` handle → actor resolver. */
    resolveMention?: MentionResolver | undefined;
    /** Optional UI label overrides for i18n/localization. */
    labels?: Record<string, string> | undefined;
    /** Optional message/channel timestamp formatter. */
    formatTime?: ((iso: string) => string) | undefined;
    /** Optional date-divider day label formatter. */
    formatDay?: ((iso: string) => string) | undefined;
  }>(),
  {
    chat: undefined,
    variant: "popup",
    corner: "bottom-right",
    side: "right",
    title: undefined,
    launcherLabel: undefined,
    defaultOpen: false,
    nameFor: undefined,
    avatarFor: undefined,
    resolveMention: undefined,
    labels: undefined,
    formatTime: undefined,
    formatDay: undefined,
  },
);

const emit = defineEmits<{
  /** Emitted whenever the window opens/closes. */
  (event: "toggle", open: boolean): void;
  /** Emitted when a channel is opened in the widget. */
  (event: "open-channel", channel: Channel): void;
}>();

// Resolve the chat the widget runs on: a passed `:chat` makes the widget
// self-contained; otherwise inherit one from an ancestor `ChatProvider` /
// `ChatomPlugin`. We then (re)provide it so this widget's OWN descendants — the
// `ChatWindow`'s list/view — can `useChatom()`. (We cannot use `useChatom()` in
// our own setup since `provide`/`inject` don't cross within a single component;
// hence the explicit inject-or-prop resolve here.)
const inherited = inject(chatomKey, null);
const chat = props.chat ?? inherited;
if (chat === null) {
  throw new Error(
    '[@axiomasoft/chatom/vue] <ChatomWidget> needs a chat. Pass :chat="chat" or wrap it in ' +
      '<ChatProvider :chat="chat"> / install ChatomPlugin.',
  );
}
provide(chatomKey, chat);
provideI18n(() => ({
  labels: props.labels,
  formatTime: props.formatTime,
  formatDay: props.formatDay,
}));

const open = ref(props.defaultOpen);
const activeChannelId = ref<string | null>(null);

// Summary unread across all channels for the acting user — read directly off the
// resolved chat (mirrors `useTotalUnread`, but bound to THIS instance, since our
// own setup is above the provider boundary).
const members = useSelector(chat.store.state, (s) => s.unreadCounts ?? {});
const totalUnread = computed(() => {
  const me = chat.effectiveActor;
  if (!me) return 0;
  const key = `${me.type}:${me.id}`;
  return Object.values(members.value).reduce((total, byActor) => total + (byActor[key] ?? 0), 0);
});

widgetSeq += 1;
const dialogId = `chatom-widget-dialog-${String(widgetSeq)}`;
const launcher = ref<{ el: HTMLButtonElement | null } | null>(null);

function setOpen(next: boolean): void {
  if (open.value === next) return;
  open.value = next;
  emit("toggle", next);
  if (!next) queueMicrotask(() => launcher.value?.el?.focus());
}

function toggle(): void { setOpen(!open.value); }
function close(): void { setOpen(false); }

function onSelect(channel: Channel): void {
  activeChannelId.value = channel.id;
  emit("open-channel", channel);
}
function onBack(): void { activeChannelId.value = null; }

const isPage = computed(() => props.variant === "page");
const shellComponent = computed(() =>
  props.variant === "drawer" ? DrawerShell : isPage.value ? PageShell : PopupShell,
);
const shellProps = computed(() =>
  props.variant === "drawer"
    ? { open: open.value, side: props.side }
    : isPage.value ? {} : { open: open.value, corner: props.corner },
);
</script>

<template>
  <div class="chatom chatom-widget">
    <!-- The shared window, framed by the selected Shell. The window is identical
         across shells; only the wrapper differs (the Shell pattern). -->
    <component
      :is="shellComponent"
      v-bind="shellProps"
      @close="close"
    >
      <ChatWindow
        :dialog-id="dialogId"
        :open="isPage || open"
        :active-channel-id="activeChannelId"
        :title="title"
        :name-for="nameFor"
        :avatar-for="avatarFor"
        :resolve-mention="resolveMention"
        @select="onSelect"
        @back="onBack"
        @close="close"
      />
    </component>

    <!-- The floating launcher (not shown for the always-on page variant). -->
    <ChatLauncher
      v-if="!isPage"
      ref="launcher"
      :open="open"
      :unread="totalUnread"
      :corner="corner"
      :label="launcherLabel"
      :controls="dialogId"
      @toggle="toggle"
    >
      <template
        v-if="$slots['launcher-icon']"
        #icon
      >
        <slot name="launcher-icon" />
      </template>
    </ChatLauncher>
  </div>
</template>
