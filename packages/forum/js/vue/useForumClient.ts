/**
 * `provideForum` / `useForumClient` (F2) — the root provide/inject pair that
 * threads the framework-agnostic {@link ForumClient} through the component tree.
 * Every forum composable resolves the client via {@link useForumClient}. Mirrors
 * `@axiomasoft/chatom/vue`'s `provideChatom` / `useChatom`.
 */

import { inject, provide } from "vue";
import type { ForumClient } from "../core/client.js";
import { forumKey } from "./keys.js";

/**
 * Provide a {@link ForumClient} instance to the current component's subtree. Call
 * once near the root (e.g. inside `ForumProvider` or via `app.use(ForumPlugin)`),
 * then any descendant composable can reach it via {@link useForumClient}.
 */
export function provideForum(client: ForumClient): void {
  provide(forumKey, client);
}

/**
 * Inject the provided {@link ForumClient}. Throws a clear, actionable error when
 * no provider is found, so a missing `<ForumProvider>` / `app.use(ForumPlugin)`
 * fails loudly at the point of use rather than as a downstream `undefined`.
 */
export function useForumClient(): ForumClient {
  const client = inject(forumKey, null);
  if (client === null) {
    throw new Error(
      "[@axiomasoft/chatom-forum/vue] No ForumClient provided. Wrap your app in " +
        '<ForumProvider :client="client"> or install the plugin via ' +
        "app.use(ForumPlugin, { client }).",
    );
  }
  return client;
}
