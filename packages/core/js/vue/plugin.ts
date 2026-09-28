/**
 * `ChatomPlugin` (U3, plan §3.3 / §5) — install a {@link ChatomChat} app-wide so
 * every component can `useChatom()` without a wrapping `<ChatProvider>`. Use the
 * component form instead when you want the chat scoped to a subtree.
 *
 *   app.use(ChatomPlugin, { chat });
 */

import type { App, Plugin } from "vue";
import type { ChatomChat } from "@axiomasoft/chatom";
import { chatomKey } from "./keys.js";

/** Options for {@link ChatomPlugin}. */
export interface ChatomPluginOptions {
  /** The headless reactive chat facade to provide app-wide. */
  chat: ChatomChat;
}

/** The Vue plugin form of {@link provideChatom}. */
export const ChatomPlugin: Plugin<ChatomPluginOptions> = {
  install(app: App, options: ChatomPluginOptions): void {
    app.provide(chatomKey, options.chat);
  },
};
