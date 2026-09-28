/**
 * `provideChatom` / `useChatom` (U3, plan §3.3) — the root provide/inject pair
 * that threads the headless {@link ChatomChat} facade through the component tree.
 * Every other composable resolves the chat via {@link useChatom}.
 */

import { inject, provide } from "vue";
import type { ChatomChat } from "@axiomasoft/chatom";
import { chatomKey } from "../keys.js";

/**
 * Provide a {@link ChatomChat} instance to the current component's subtree. Call
 * once near the root (e.g. inside `ChatProvider`), then any descendant composable
 * can reach it via {@link useChatom}.
 */
export function provideChatom(chat: ChatomChat): void {
  provide(chatomKey, chat);
}

/**
 * Inject the provided {@link ChatomChat}. Throws a clear, actionable error when
 * no provider is found, so a missing `<ChatProvider>` / `app.use(ChatomPlugin)`
 * fails loudly at the point of use rather than as a downstream `undefined`.
 */
export function useChatom(): ChatomChat {
  const chat = inject(chatomKey, null);
  if (chat === null) {
    throw new Error(
      "[@axiomasoft/chatom/vue] No ChatomChat provided. Wrap your app in <ChatProvider :chat=\"chat\"> " +
        "or install the plugin via app.use(ChatomPlugin, { chat }).",
    );
  }
  return chat;
}
