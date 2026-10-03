/**
 * `@axiomasoft/chatom-forum/vue` (F2) — the Vue 3 UI layer for the chatom forum.
 *
 * A THIN adapter over the framework-agnostic {@link ForumClient} (the package's
 * `.` entry, built in F1): provide/inject the client, then compose reactive
 * feeds/actions and mount the SFCs. It reuses `@axiomasoft/chatom/vue` for the rich-document
 * renderer (`ChatomContent`) and the shared components (`Avatar`) + design tokens —
 * nothing is duplicated. All chat/forum transport lives in the clients.
 *
 * Consumers register the client once (plugin OR provider component) and drop the
 * components in:
 *
 *   import { createForumClient } from "@axiomasoft/chatom-forum";
 *   import { ForumPlugin, ForumTopicList } from "@axiomasoft/chatom-forum/vue";
 *   import "@axiomasoft/chatom/vue/style.css";
 *   import "@axiomasoft/chatom-forum/vue/style.css";
 *   app.use(ForumPlugin, { client: createForumClient({ baseUrl }) });
 *
 * Public surface: the provider/plugin, every composable, and the components.
 *
 * The component styles collect into `@axiomasoft/chatom-forum/vue/style.css` (a single CSS
 * file emitted from the SFCs at build time) — import it once in the host.
 */

// -- provide/inject + plugin --------------------------------------------------
export { provideForum, useForumClient } from "./useForumClient.js";
export { forumKey } from "./keys.js";
export { ForumPlugin, type ForumPluginOptions } from "./plugin.js";
export { default as ForumProvider } from "./ForumProvider.vue";

// -- composables --------------------------------------------------------------
export {
  useForumTopics,
  createForumTopics,
  type UseForumTopics,
  type UseForumTopicsOptions,
} from "./useForumTopics.js";
export {
  useForumTopic,
  createForumTopic,
  type UseForumTopic,
} from "./useForumTopic.js";
export {
  useForumVote,
  createForumVote,
  type UseForumVote,
  type ApplyVoteProjection,
} from "./useForumVote.js";
export {
  useAcceptAnswer,
  createAcceptAnswer,
  type UseAcceptAnswer,
  type MarkAccepted,
} from "./useAcceptAnswer.js";
export {
  useCreateTopic,
  createCreateTopic,
  type UseCreateTopic,
} from "./useCreateTopic.js";
export {
  useForumTaxonomy,
  createForumTaxonomy,
  type UseForumTaxonomy,
} from "./useForumTaxonomy.js";
export {
  useForumSearch,
  createForumSearch,
  type UseForumSearch,
} from "./useForumSearch.js";

// -- components ---------------------------------------------------------------
export { default as ForumTopicList } from "./ForumTopicList.vue";
export { default as ForumTopicView } from "./ForumTopicView.vue";
export { default as ForumPostCard } from "./ForumPostCard.vue";
export { default as ForumTopicComposer } from "./ForumTopicComposer.vue";
export { default as ForumSearch } from "./ForumSearch.vue";

import type { Component } from "vue";
import type { ChatomPlugin } from "@axiomasoft/chatom";

export function forum(): ChatomPlugin<Component> {
  return { id: "chatom.forum", nodes: [], renderers: {} };
}
