import { getCurrentInstance, type Component, type Plugin } from "vue";
import {
  RendererRegistry,
  type ChatomChat,
  type ChatomPlugin,
} from "@axiomasoft/chatom";
import { extensionsKey, provideExtensions, useExtensions } from "./content/nodes.js";
import { chatomKey, provideAppI18n } from "./keys.js";

export { RendererRegistry, ChatomRegistryError } from "@axiomasoft/chatom";

export interface CreateChatomOptions {
  chat?: ChatomChat;
  plugins?: readonly ChatomPlugin<Component>[];
  /** Optional UI label overrides for i18n/localization. */
  labels?: Record<string, string>;
  /** Optional message/channel timestamp formatter. */
  formatTime?: (iso: string) => string;
  /** Optional date-divider day label formatter. */
  formatDay?: (iso: string) => string;
}

/** Install a separate renderer snapshot in each Vue application. */
export function createChatom(options: CreateChatomOptions = {}): Plugin {
  return {
    install(app) {
      const registry = new RendererRegistry<Component>();
      for (const plugin of options.plugins ?? []) {
        for (const [slug, renderer] of Object.entries(plugin.renderers ?? {})) {
          registry.register(slug, renderer);
        }
      }
      app.provide(extensionsKey, registry.freeze());
      if (options.chat) app.provide(chatomKey, options.chat);
      provideAppI18n(app, options);
    },
  };
}

/** Register in setup(); inherited and earlier local registrations are checked. */
export function registerNodeRenderer(
  slug: string,
  component: Component,
  options: { replace?: boolean } = {},
): void {
  const instance = getCurrentInstance();
  if (!instance) throw new Error("registerNodeRenderer must be called in setup()");
  // inject() reads ancestors, so also consult this setup's own provide() calls.
  const local = (instance as typeof instance & {
    provides: Record<symbol, Readonly<Record<string, Component>>>;
  }).provides[extensionsKey as symbol];
  const registry = new RendererRegistry<Component>(local ?? useExtensions());
  registry.register(slug, component, options);
  provideExtensions(registry.freeze());
}
