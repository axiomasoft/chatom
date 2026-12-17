<script setup lang="ts">
/**
 * `ChannelView` — the per-channel
 * container. Composes the header + `MessageList` + `TypingIndicator` +
 * `MessageInput` for `channelId` and wires the failed-message `retry` through
 * `useSendMessage`. Typing start is driven off the composer's `typing` event.
 *
 * It gives the header an avatar + member-count subtitle and forwards the
 * display flags (`own`/`grouped`) through the `#message` slot, without changing
 * the override surface.
 *
 * Component-override: every region is a named slot that receives the
 * data/handles it needs, so a consumer can replace the header, each message row
 * (`#message`), or the whole input without forking the container. Each slot
 * falls back to the default base component.
 */
import { computed, type Component } from "vue";
import type { ActorRef, StoredMessage } from "@axiomasoft/chatom";
import { useChatom } from "../composables/useChatom.js";
import type { ComposerBeforeSend, ComposerDraftAdapter, ComposerDraftState } from "../composables/useComposerDraft.js";
import type { MentionResolver } from "./mentions.js";
import { useChannel } from "../composables/useChannel.js";
import { useSendMessage } from "../composables/useSendMessage.js";
import { useTyping } from "../composables/useTyping.js";
import { resolveComponent, useComponents } from "./registry.js";
import MessageList from "./MessageList.vue";
import DefaultMessageInput from "./MessageInput.vue";
import DefaultTypingIndicator from "./TypingIndicator.vue";
import DefaultAvatar from "./Avatar.vue";

const props = defineProps<{
  /** The channel to render. */
  channelId: string;
  /** Map an author id → display name for message rows. */
  nameFor?: ((userId: string, actor: ActorRef) => string | undefined) | undefined;
  /** Map an author id → avatar url for message rows. */
  avatarFor?: ((userId: string, actor: ActorRef) => string | null | undefined) | undefined;
  /** Handle → actor resolver for `@mention` chips in message bodies. */
  resolveMention?: MentionResolver | undefined;
  draftAdapter?: ComposerDraftAdapter | undefined;
  beforeSend?: ComposerBeforeSend | undefined;
}>();

const { channel, members } = useChannel(() => props.channelId);
const { retry } = useSendMessage(() => props.channelId);
const { start: startTyping } = useTyping(() => props.channelId);
const chat = useChatom();
const emit = defineEmits<{ "draft-state": [state: ComposerDraftState] }>();

// Registry-resolved sub-components: a consumer can swap the composer,
// the typing indicator or the avatar globally without touching this container.
const registry = useComponents();
const InputComponent = computed<Component>(() =>
  resolveComponent(registry, "MessageInput", DefaultMessageInput),
);
const TypingComponent = computed<Component>(() =>
  resolveComponent(registry, "TypingIndicator", DefaultTypingIndicator),
);
const AvatarComponent = computed<Component>(() =>
  resolveComponent(registry, "Avatar", DefaultAvatar),
);

const title = computed(() => channel.value?.name ?? props.channelId);
const memberCount = computed(
  () => channel.value?.member_count ?? members.value.length,
);

function onRetry(localId: string): void {
  void retry(localId);
}

function onTyping(): void {
  void startTyping().catch(() => { /* Typing is best effort. */ });
}

const typingListeners = computed(() => {
  const channel = chat.channel(props.channelId);
  return {
    typing: onTyping,
    "typing-stop": () => {
      void channel.stopTyping().catch(() => { /* The server TTL also clears typing. */ });
    },
  };
});

const composerProps = computed(() => ({
  ...(props.draftAdapter ? { draftAdapter: props.draftAdapter } : {}),
  ...(props.beforeSend ? { beforeSend: props.beforeSend } : {}),
}));
</script>

<template>
  <div class="chatom-channel-view">
    <slot
      name="header"
      :channel="channel"
      :title="title"
    >
      <header class="chatom-channel-view__header">
        <component
          :is="AvatarComponent"
          :id="channelId"
          :name="title"
        />
        <span class="chatom-channel-view__header-text">
          <span class="chatom-channel-view__title">{{ title }}</span>
          <span
            v-if="memberCount"
            class="chatom-channel-view__subtitle"
          >
            {{ memberCount }} {{ memberCount === 1 ? "member" : "members" }}
          </span>
        </span>
      </header>
    </slot>

    <MessageList
      :channel-id="channelId"
      :name-for="nameFor"
      :avatar-for="avatarFor"
      :resolve-mention="resolveMention"
      @retry="onRetry"
    >
      <template
        v-if="$slots.message"
        #message="slotProps: {
          message: StoredMessage;
          own: boolean;
          grouped: boolean;
          retry: (id: string) => void;
        }"
      >
        <slot
          name="message"
          v-bind="slotProps"
        />
      </template>
    </MessageList>

    <slot
      name="typing"
      :channel-id="channelId"
    >
      <component
        :is="TypingComponent"
        :channel-id="channelId"
      />
    </slot>

    <slot
      name="input"
      :channel-id="channelId"
      :on-typing="onTyping"
    >
      <component
        :is="InputComponent"
        :key="channelId"
        :channel-id="channelId"
        v-bind="composerProps"
        v-on="typingListeners"
        @draft-state="emit('draft-state', $event)"
      >
        <template
          v-if="$slots['draft-status']"
          #draft-status="status"
        >
          <slot
            name="draft-status"
            v-bind="status"
          />
        </template>
      </component>
    </slot>
  </div>
</template>
