<script setup lang="ts">
/**
 * `Avatar` — a user/channel avatar. Renders the image when a `src` is
 * given (and has not failed to load); otherwise a deterministic initials chip
 * whose background colour is derived from `id`, so the same actor always gets
 * the same colour across the UI.
 *
 * Used by `MessageItem`, `ChannelList` and the channel header. It is also a
 * registry-override point (`Avatar`) — a consumer can replace every avatar at
 * once via `provideComponents({ Avatar: MyAvatar })`.
 *
 * Props are the stable override contract: an override receives the same
 * `{ id, name, src, size }` the default does.
 */
import { computed, ref, watch } from "vue";
import { safeMediaUrl } from "../../core/url.js";
import { resolveAvatarDisplay } from "../../shared/avatar.js";

defineOptions({ name: "ChatomAvatar" });

const props = withDefaults(
  defineProps<{
    /** Stable id the fallback colour is derived from (user/channel id). */
    // eslint-disable-next-line vue/require-default-prop -- Absence selects the wire or renderer fallback.
    id?: string;
    /** Display name; its first letter is the initials fallback. */
    // eslint-disable-next-line vue/require-default-prop -- Absence selects the wire or renderer fallback.
    name?: string | null;
    /** Image URL. When absent or it fails to load, initials render instead. */
    // eslint-disable-next-line vue/require-default-prop -- Absence selects the wire or renderer fallback.
    src?: string | null;
    /** `sm` shrinks the chip (grouped rows); `md` is the default. */
    size?: "sm" | "md";
  }>(),
  { size: "md" },
);

/** Flips to true if the <img> errors, so we fall back to initials. */
const broken = ref(false);
watch(
  () => props.src,
  () => {
    broken.value = false;
  },
);

const safeSrc = computed(() => safeMediaUrl(props.src));
const display = computed(() => resolveAvatarDisplay(props.id, props.name));
</script>

<template>
  <img
    v-if="safeSrc !== undefined && !broken"
    class="chatom-avatar chatom-avatar--image"
    :class="{ 'chatom-avatar--sm': size === 'sm' }"
    :src="safeSrc"
    :alt="display.label"
    loading="lazy"
    @error="broken = true"
  >
  <span
    v-else
    class="chatom-avatar"
    :class="{
      'chatom-avatar--sm': size === 'sm',
      'chatom-avatar--tinted': display.hue !== null,
    }"
    :style="display.hue === null ? undefined : { '--chatom-avatar-hue': String(display.hue) }"
    :title="display.label || undefined"
    aria-hidden="true"
  >
    {{ display.initial }}
  </span>
</template>
