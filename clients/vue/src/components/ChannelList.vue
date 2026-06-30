<script setup lang="ts">
/**
 * `ChannelList` (U3, plan §3.3) — renders the reactive channel list from
 * `useChannels` and emits `select` when an item is activated. Headless-leaning:
 * minimal markup with `chatom-*` class hooks and no hard styling.
 *
 * Customization:
 *  - `#item` slot overrides a single row (receives `{ channel, select }`).
 *  - `#loading` / `#empty` slots cover those states.
 */
import type { Channel } from "@chatom/client";
import { useChannels } from "../composables/useChannels.js";

defineProps<{
  /** Id of the currently-active channel, to mark the selected row. */
  activeChannelId?: string;
}>();

const emit = defineEmits<{
  /** Fired with the channel the user activated. */
  (event: "select", channel: Channel): void;
}>();

const { channels, loading, error } = useChannels();

function select(channel: Channel): void {
  emit("select", channel);
}
</script>

<template>
  <div class="chatom-channel-list">
    <slot v-if="loading && channels.length === 0" name="loading">
      <div class="chatom-channel-list__loading">Loading channels…</div>
    </slot>

    <slot v-else-if="error && channels.length === 0" name="error" :error="error">
      <div class="chatom-channel-list__error">Failed to load channels.</div>
    </slot>

    <slot v-else-if="channels.length === 0" name="empty">
      <div class="chatom-channel-list__empty">No channels yet.</div>
    </slot>

    <ul v-else class="chatom-channel-list__items">
      <li
        v-for="channel in channels"
        :key="channel.id"
        class="chatom-channel-list__item"
        :class="{ 'chatom-channel-list__item--active': channel.id === activeChannelId }"
      >
        <slot name="item" :channel="channel" :select="() => select(channel)">
          <button
            type="button"
            class="chatom-channel-list__button"
            @click="select(channel)"
          >
            {{ channel.name ?? channel.id }}
          </button>
        </slot>
      </li>
    </ul>
  </div>
</template>
