/**
 * `@axiomasoft/chatom-poll/vue` (Slice 7c) — the poll extension renderer for chatom.
 *
 * Ships a single Vue renderer for the `chatom.poll` extension node plus a tiny
 * helper map for `provideExtensions`. It is a THIN renderer over the `@axiomasoft/chatom/vue`
 * SDK: all transport/state/dedup logic lives in `@axiomasoft/chatom`/`@axiomasoft/chatom/vue`
 * (this package does not fork the registry/action/store machinery).
 *
 * @example
 *   import { provideExtensions } from "@axiomasoft/chatom/vue";
 *   import { pollExtensions } from "@axiomasoft/chatom-poll/vue";
 *   provideExtensions(pollExtensions);   // registers { "chatom.poll": PollRenderer }
 */

import type { ExtensionRegistry } from "@axiomasoft/chatom/vue";
import PollRenderer from "./PollRenderer.vue";

export { PollRenderer };

/** The slug this package renders. */
export const POLL_EXTENSION_SLUG = "chatom.poll";

/**
 * A ready-made `provideExtensions` map registering {@link PollRenderer} under the
 * `chatom.poll` slug. Spread or pass directly into `provideExtensions`.
 */
export const pollExtensions: ExtensionRegistry = {
  [POLL_EXTENSION_SLUG]: PollRenderer,
};

import type { Component } from "vue";
import type { ChatomPlugin } from "@axiomasoft/chatom";

/** Declare this package's nodes and renderers for createChatom(). */
export function poll(): ChatomPlugin<Component> {
  return { id: "chatom.poll", nodes: [{ slug: "chatom.poll", version: 1 }], renderers: { "chatom.poll": PollRenderer } };
}
