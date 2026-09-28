<script setup lang="ts">
/**
 * `ForumProvider` (F2) — the root provider for the Vue forum layer. Accepts a
 * framework-agnostic {@link ForumClient} and provides it to the subtree via
 * `provideForum`, so every descendant forum composable/component can
 * `useForumClient()`. Renders only its default slot (headless-leaning).
 *
 * Equivalent to `app.use(ForumPlugin, { client })`; use the component form when
 * you want the forum scoped to a subtree rather than the whole app.
 */
import type { ForumClient } from "../core/client.js";
import { provideForum } from "./useForumClient.js";

const props = defineProps<{
  /** The framework-agnostic forum client to provide to the subtree. */
  client: ForumClient;
}>();

provideForum(props.client);
</script>

<template>
  <slot />
</template>
