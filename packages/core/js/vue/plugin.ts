/**
 * `ChatomPlugin` — install a {@link ChatomChat} app-wide so
 * every component can `useChatom()` without a wrapping `<ChatProvider>`. Use the
 * component form instead when you want the chat scoped to a subtree.
 *
 *   app.use(ChatomPlugin, { chat });
 */

import type { App, Plugin } from "vue";
import type { ChatomChat } from "@axiomasoft/chatom";
import { chatomKey, provideAppI18n } from "./keys.js";

/** Options for {@link ChatomPlugin}. */
export interface ChatomPluginOptions {
  /** The headless reactive chat facade to provide app-wide. */
  chat: ChatomChat;
  /** Optional UI label overrides for i18n/localization. */
  labels?: Record<string, string>;
  /** Optional message/channel timestamp formatter. */
  formatTime?: (iso: string) => string;
  /** Optional date-divider day label formatter. */
  formatDay?: (iso: string) => string;
}

/** The Vue plugin form of {@link provideChatom}. */
export const ChatomPlugin: Plugin<ChatomPluginOptions> = {
  install(app: App, options: ChatomPluginOptions): void {
    app.provide(chatomKey, options.chat);
    provideAppI18n(app, options);
  },
};
