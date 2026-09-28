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
