<script setup lang="ts">
/**
 * `ChatWindow` — the window shared by every Shell.
 *
 * It is the SAME content regardless of how it is framed (popup / drawer / page):
 * a two-mode screen that flips between the channel LIST (`ChannelList`) and a
 * SELECTED channel (`ChannelView` + a back button). The Shell around it only
 * supplies positioning, sizing and animation — the dialog semantics live here so
 * a11y behaviour does not fork per Shell.
 *
 * A11y:
 *  - `role="dialog"` + `aria-modal="true"` + a labelled heading;
 *  - a self-contained focus trap (Tab cycles inside, focus enters on open and
 *    returns to the launcher on close) via {@link useFocusTrap};
 *  - Esc closes (emitted as `close` so the owner restores its own state);
 *  - the window root is `tabindex="-1"` so it can hold focus when empty.
 *
 * State is OWNED BY THE WIDGET, threaded in as props (`activeChannelId`), so the
 * same window can be embedded under different Shells and stays a pure view. The
 * list/channel pieces and their overrides come straight from the embedded layout — this is a
 * composition, it adds no new chat logic.
 */
import { computed, ref, watch } from "vue";
import type { ActorRef, Channel } from "@axiomasoft/chatom";
import { useChatom } from "../composables/useChatom.js";
import { useI18n } from "../keys.js";
import { useSignal } from "../reactivity.js";
import type { MentionResolver } from "../components/mentions.js";
import ChannelList from "../components/ChannelList.vue";
import ChannelView from "../components/ChannelView.vue";
import { useFocusTrap } from "./useFocusTrap.js";

const props = withDefaults(
  defineProps<{
    /** The currently-open channel, or null to show the channel list. */
    activeChannelId?: string | null | undefined;
    /** Whether the dialog is open (drives the focus trap). */
    open?: boolean | undefined;
    /** Stable id so the launcher's `aria-controls` can point at this dialog. */
    dialogId?: string | undefined;
    /** Window heading (and the dialog's accessible name). */
    title?: string | undefined;
    /** Author id → display name for message rows + headers. */
    nameFor?: ((userId: string, actor: ActorRef) => string | undefined) | undefined;
    /** Author id → avatar url for message rows + headers. */
    avatarFor?: ((userId: string, actor: ActorRef) => string | null | undefined) | undefined;
    /** `@mention` handle → actor resolver for message bodies. */
    resolveMention?: MentionResolver | undefined;
  }>(),
  {
    activeChannelId: null,
    open: true,
    dialogId: "chatom-widget-dialog",
    title: undefined,
    nameFor: undefined,
    avatarFor: undefined,
    resolveMention: undefined,
  },
);

const emit = defineEmits<{
  /** User picked a channel from the list. */
  (event: "select", channel: Channel): void;
  /** User asked to go back to the channel list. */
  (event: "back" | "close"): void;
}>();

const chat = useChatom();
const { t } = useI18n();
const state = useSignal(chat.store.state);

const windowRef = ref<HTMLElement | null>(null);
useFocusTrap(windowRef, computed(() => props.open));

const inChannel = computed(() => props.activeChannelId != null);
const heading = computed(() => {
  const id = props.activeChannelId;
  return id == null ? (props.title ?? t("messages", "Messages")) : (state.value.channels[id]?.name ?? id);
});

const liveMessage = ref("");
const newestId = computed<string | null>(() =>
  props.activeChannelId != null ? (state.value.messageIds[props.activeChannelId]?.[0] ?? null) : null,
);

watch(newestId, (messageId, previous) => {
  if (messageId == null || previous == null || messageId === previous || props.activeChannelId == null) {
    return;
  }
  const message = state.value.messages[props.activeChannelId]?.[messageId];
  const me = chat.effectiveActor;
  if (!message || (me?.type === message.sender.type && me.id === message.sender.id)) {
    return;
  }
  const who = props.nameFor?.(message.sender.id, message.sender) ?? message.sender.id;
  const prefix = t("newMessageFrom", "");
  liveMessage.value = prefix ? `${prefix} ${who}` : `New message from ${who}`;
});

watch(
  () => props.activeChannelId,
  () => {
    liveMessage.value = "";
  },
);

function onKeydown(event: KeyboardEvent): void {
  if (event.key === "Escape") {
    event.stopPropagation();
    emit("close");
  }
}
</script>

<template>
  <section
    :id="dialogId"
    ref="windowRef"
    part="window"
    class="chatom-window"
    :class="{ 'chatom-window--channel': inChannel }"
    role="dialog"
    aria-modal="true"
    :aria-label="heading"
    tabindex="-1"
    @keydown="onKeydown"
  >
    <header
      part="header"
      class="chatom-window__bar"
    >
      <button
        v-if="inChannel"
        type="button"
        class="chatom-window__nav"
        data-testid="widget-back"
        :aria-label="t('backToConversations', 'Back to conversations')"
        @click="emit('back')"
      >
        <svg
          viewBox="0 0 24 24"
          width="20"
          height="20"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
          aria-hidden="true"
        >
          <path d="M15 18l-6-6 6-6" />
        </svg>
      </button>

      <h2 class="chatom-window__title">
        {{ heading }}
      </h2>

      <button
        type="button"
        class="chatom-window__nav chatom-window__close"
        :aria-label="t('closeChat', 'Close chat')"
        @click="emit('close')"
      >
        <svg
          viewBox="0 0 24 24"
          width="20"
          height="20"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
          aria-hidden="true"
        >
          <path d="M6 6l12 12M18 6 6 18" />
        </svg>
      </button>
    </header>

    <div class="chatom-window__body">
      <!-- LIST mode -->
      <ChannelList
        v-if="!inChannel"
        :active-channel-id="activeChannelId ?? undefined"
        @select="(channel: Channel) => emit('select', channel)"
      />

      <!-- CHANNEL mode -->
      <ChannelView
        v-else-if="activeChannelId != null"
        :key="activeChannelId"
        :channel-id="activeChannelId"
        :name-for="nameFor"
        :avatar-for="avatarFor"
        :resolve-mention="resolveMention"
      />
    </div>

    <!-- Polite live region: announces new arrivals without moving focus. -->
    <p
      class="chatom-visually-hidden"
      aria-live="polite"
      aria-atomic="true"
    >
      {{ liveMessage }}
    </p>
  </section>
</template>
