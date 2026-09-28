<script setup lang="ts">
/**
 * `ChatProvider` (U3, plan §3.3) — the root provider. Accepts a headless
 * `ChatomChat` and provides it to the subtree via `provideChatom`, so every
 * descendant composable/component can `useChatom()`. Renders only its default
 * slot — it owns no markup of its own (headless-leaning).
 *
 * Equivalent to `app.use(ChatomPlugin, { chat })`; use the component form when
 * you want the chat scoped to a subtree rather than the whole app.
 */
import type { ChatomChat } from "@axiomasoft/chatom";
import { provideChatom } from "../composables/useChatom.js";

const props = defineProps<{
  /** The headless reactive chat facade to provide to the subtree. */
  chat: ChatomChat;
}>();

provideChatom(props.chat);
</script>

<template>
  <slot />
</template>
