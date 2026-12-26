<script setup lang="ts">
/**
 * `ChannelList` — renders the reactive
 * channel list from `useChannels` and emits `select` when an item is activated.
 *
 * It enriches the default row with an avatar, the channel name, the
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
import { useI18n } from "../keys.js";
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
const { t, time } = useI18n();

// Project the member roster so unread badges track `message.read` broadcasts.
const chat = useChatom();
const allMembers = useSelector(chat.store.state, (s) => s.unreadCounts ?? {});

// A consumer can swap the whole row via the `ChannelPreview` registry key, or
// the avatar alone via `Avatar`.
const registry = useComponents();
const PreviewComponent = computed<Component | null>(
  () => registry.ChannelPreview ?? null,
);
const AvatarComponent = computed<Component>(() =>
  resolveComponent(registry, "Avatar", DefaultAvatar),
);

const rows = computed(() => {
  const me = chat.effectiveActor;
  const actorKey = me ? `${me.type}:${me.id}` : undefined;
  const unreadByChannel = allMembers.value;
  return channels.value.map((channel) => ({
    channel,
    name: channel.name ?? channel.id,
    time: time(channel.last_message_at),
    unread: actorKey ? (unreadByChannel[channel.id]?.[actorKey] ?? 0) : 0,
  }));
});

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
        {{ t("loadingChannels", "Loading channels…") }}
      </div>
    </slot>

    <slot
      v-else-if="error && isEmpty"
      name="error"
      :error="error"
    >
      <div class="chatom-channel-list__error">
        {{ t("failedChannels", "Failed to load channels.") }}
      </div>
    </slot>

    <slot
      v-else-if="isEmpty"
      name="empty"
    >
      <div class="chatom-channel-list__empty">
        {{ t("noChannels", "No channels yet.") }}
      </div>
    </slot>

    <ul
      v-else
      class="chatom-channel-list__items"
    >
      <li
        v-for="row in rows"
        :key="row.channel.id"
        class="chatom-channel-list__item"
        :class="{
          'chatom-channel-list__item--active': row.channel.id === activeChannelId,
        }"
      >
        <slot
          name="item"
          :channel="row.channel"
          :select="() => select(row.channel)"
          :unread="row.unread"
        >
          <component
            :is="PreviewComponent"
            v-if="PreviewComponent"
            :channel="row.channel"
            :unread="row.unread"
            :active="row.channel.id === activeChannelId"
            @select="select(row.channel)"
          />
          <button
            v-else
            type="button"
            class="chatom-channel-list__button"
            data-testid="channel-list-item"
            @click="select(row.channel)"
          >
            <component
              :is="AvatarComponent"
              :id="row.channel.id"
              :name="row.name"
            />
            <span class="chatom-channel-list__main">
              <span class="chatom-channel-list__top">
                <span class="chatom-channel-list__name">{{
                  row.name
                }}</span>
                <time
                  v-if="row.time"
                  class="chatom-channel-list__time"
                >
                  {{ row.time }}
                </time>
              </span>
              <span class="chatom-channel-list__preview">
                {{ row.channel.member_count }} {{ t("members", "members") }}
              </span>
            </span>
            <span
              v-if="row.unread > 0"
              class="chatom-badge"
              :aria-label="`${row.unread} ${t('unread', 'unread')}`"
            >
              {{ row.unread }}
            </span>
          </button>
        </slot>
      </li>
    </ul>
  </div>
</template>
