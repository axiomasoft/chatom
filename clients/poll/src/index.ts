/**
 * `@chatom/poll` (Slice 7c) — the poll extension renderer for chatom.
 *
 * Ships a single Vue renderer for the `chatom.poll` extension node plus a tiny
 * helper map for `provideExtensions`. It is a THIN renderer over the `@chatom/vue`
 * SDK: all transport/state/dedup logic lives in `@chatom/client`/`@chatom/vue`
 * (this package does not fork the registry/action/store machinery).
 *
 * @example
 *   import { provideExtensions } from "@chatom/vue";
 *   import { pollExtensions } from "@chatom/poll";
 *   provideExtensions(pollExtensions);   // registers { "chatom.poll": PollRenderer }
 */

import type { ExtensionRegistry } from "@chatom/vue";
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
