<script setup lang="ts">
/**
 * `ChannelList` (U3, plan §3.3; styled in U4a, plan §4.4) — renders the reactive
 * channel list from `useChannels` and emits `select` when an item is activated.
 *
 * U4a enriches the default row with an avatar, the channel name, the
 * last-message time, and the acting user's unread badge (read off the member
 * roster in the store, kept reactive). The row stays a single `button` so the
 * existing click/select contract and `chatom-channel-list__button` hook are
 * preserved; a consumer can still replace the whole row via the `#item` slot.
 *
 * Customization:
 *  - `#item` slot overrides a single row (receives `{ channel, select, unread }`).
 *  - `#loading` / `#empty` slots cover those states.
 */
import { computed, type Component } from "vue";
import type { Channel } from "@axiomasoft/chatom";
import { useChannels } from "../composables/useChannels.js";
import { useChatom } from "../composables/useChatom.js";
import { useSelector } from "../reactivity.js";
import { resolveComponent, useComponents } from "./registry.js";
import DefaultAvatar from "./Avatar.vue";

defineProps<{
  /** Id of the currently-active channel, to mark the selected row. */
  activeChannelId?: string | undefined;
}>();

const emit = defineEmits</** Fired with the channel the user activated. */
(event: "select", channel: Channel) => void>();

const { channels, loading, error } = useChannels();

// Project the member roster so unread badges track `message.read` broadcasts.
const chat = useChatom();
const allMembers = useSelector(chat.store.state, (s) => s.members);

// A consumer can swap the whole row via the `ChannelPreview` registry key, or
// the avatar alone via `Avatar`.
const registry = useComponents();
const PreviewComponent = computed<Component | null>(
  () => registry.ChannelPreview ?? null,
);
const AvatarComponent = computed<Component>(() =>
  resolveComponent(registry, "Avatar", DefaultAvatar),
);

function unreadFor(channelId: string): number {
  const me = chat.effectiveUserId;
  if (me === undefined) {
    return 0;
  }
  return allMembers.value[channelId]?.[`user:${me}`]?.unread_count ?? 0;
}

function nameOf(channel: Channel): string {
  return channel.name ?? channel.id;
}

/** `HH:MM` from the channel's last-activity timestamp; empty when absent. */
function timeOf(channel: Channel): string {
  const iso = channel.last_message_at;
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
}

function select(channel: Channel): void {
  emit("select", channel);
}

const isEmpty = computed(() => channels.value.length === 0);
</script>

<template>
  <div class="chatom-channel-list">
    <slot
      v-if="loading && isEmpty"
      name="loading"
    >
      <div class="chatom-channel-list__loading">
        Loading channels…
      </div>
    </slot>

    <slot
      v-else-if="error && isEmpty"
      name="error"
      :error="error"
    >
      <div class="chatom-channel-list__error">
        Failed to load channels.
      </div>
    </slot>

    <slot
      v-else-if="isEmpty"
      name="empty"
    >
      <div class="chatom-channel-list__empty">
        No channels yet.
      </div>
    </slot>

    <ul
      v-else
      class="chatom-channel-list__items"
    >
      <li
        v-for="channel in channels"
        :key="channel.id"
        class="chatom-channel-list__item"
        :class="{
          'chatom-channel-list__item--active': channel.id === activeChannelId,
        }"
      >
        <slot
          name="item"
          :channel="channel"
          :select="() => select(channel)"
          :unread="unreadFor(channel.id)"
        >
          <component
            :is="PreviewComponent"
            v-if="PreviewComponent"
            :channel="channel"
            :unread="unreadFor(channel.id)"
            :active="channel.id === activeChannelId"
            @select="select(channel)"
          />
          <button
            v-else
            type="button"
            class="chatom-channel-list__button"
            data-testid="channel-list-item"
            @click="select(channel)"
          >
            <component
              :is="AvatarComponent"
              :id="channel.id"
              :name="nameOf(channel)"
            />
            <span class="chatom-channel-list__main">
              <span class="chatom-channel-list__top">
                <span class="chatom-channel-list__name">{{
                  nameOf(channel)
                }}</span>
                <time
                  v-if="timeOf(channel)"
                  class="chatom-channel-list__time"
                >
                  {{ timeOf(channel) }}
                </time>
              </span>
              <span class="chatom-channel-list__preview">
                {{ channel.member_count }} members
              </span>
            </span>
            <span
              v-if="unreadFor(channel.id) > 0"
              class="chatom-badge"
              :aria-label="`${unreadFor(channel.id)} unread`"
            >
              {{ unreadFor(channel.id) }}
            </span>
          </button>
        </slot>
      </li>
    </ul>
  </div>
</template>
