/**
 * `ForumPlugin` (F2) — install a {@link ForumClient} app-wide so every forum
 * component/composable can `useForumClient()` without a wrapping `<ForumProvider>`.
 * Mirrors `@axiomasoft/chatom/vue`'s `ChatomPlugin`.
 *
 *   app.use(ForumPlugin, { client });
 */

import type { App, Plugin } from "vue";
import type { ForumClient } from "../core/client.js";
import { forumKey } from "./keys.js";

/** Options for {@link ForumPlugin}. */
export interface ForumPluginOptions {
  /** The framework-agnostic forum client to provide app-wide. */
  client: ForumClient;
}

/** The Vue plugin form of {@link provideForum}. */
export const ForumPlugin: Plugin<ForumPluginOptions> = {
  install(app: App, options: ForumPluginOptions): void {
    app.provide(forumKey, options.client);
  },
};
