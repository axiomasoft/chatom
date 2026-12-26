<script setup lang="ts">
/**
 * `ChatProvider` — the root provider. Accepts a headless
 * `ChatomChat` and provides it to the subtree via `provideChatom`, so every
 * descendant composable/component can `useChatom()`. Renders only its default
 * slot — it owns no markup of its own (headless-leaning).
 *
 * Equivalent to `app.use(ChatomPlugin, { chat })`; use the component form when
 * you want the chat scoped to a subtree rather than the whole app.
 */
import { computed, defineComponent, type PropType } from "vue";
import type { ChatomChat } from "@axiomasoft/chatom";
import { provideChatom } from "../composables/useChatom.js";
import { provideI18n } from "../keys.js";

const props = defineProps<{
  /** The headless reactive chat facade to provide to the subtree. */
  chat: ChatomChat;
  /** Optional UI label overrides for i18n/localization. */
  labels?: Record<string, string> | undefined;
  /** Optional message/channel timestamp formatter. */
  formatTime?: ((iso: string) => string) | undefined;
  /** Optional date-divider day label formatter. */
  formatDay?: ((iso: string) => string) | undefined;
}>();

provideI18n(() => ({
  labels: props.labels,
  formatTime: props.formatTime,
  formatDay: props.formatDay,
}));

const identities = new WeakMap<ChatomChat, number>();
let nextIdentity = 0;
const frameKey = computed(() => {
  const known = identities.get(props.chat);
  if (known !== undefined) return known;
  const identity = ++nextIdentity;
  identities.set(props.chat, identity);
  return identity;
});

const Frame = defineComponent({
  name: "ChatProviderFrame",
  props: {
    chat: { type: Object as PropType<ChatomChat>, required: true },
  },
  setup(frameProps, { slots }) {
    provideChatom(frameProps.chat);
    return () => slots.default?.();
  },
});
</script>

<template>
  <Frame
    :key="frameKey"
    :chat="props.chat"
  >
    <slot />
  </Frame>
</template>
