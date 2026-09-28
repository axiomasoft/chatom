/**
 * `@axiomasoft/chatom-voice/vue` (Slice 2b) — the voice-message extension renderer for chatom.
 *
 * Ships a single render-only Vue player for the `chatom.voice` extension node plus
 * a tiny helper map for `provideExtensions`. It is a THIN, RENDER-ONLY renderer
 * over the `@axiomasoft/chatom/vue` SDK: it makes NO server calls — it resolves the voice
 * attachment from the message's `attachments[]` (threaded by `ChatomContent`) and
 * plays it locally through a single `HTMLAudioElement`.
 *
 * @example
 *   import { provideExtensions } from "@axiomasoft/chatom/vue";
 *   import { voiceExtensions } from "@axiomasoft/chatom-voice/vue";
 *   provideExtensions(voiceExtensions);   // registers { "chatom.voice": VoiceRenderer }
 */

import type { ExtensionRegistry } from "@axiomasoft/chatom/vue";
import VoiceRenderer from "./VoiceRenderer.vue";

export { VoiceRenderer };

/** The slug this package renders. */
export const VOICE_EXTENSION_SLUG = "chatom.voice";

/**
 * A ready-made `provideExtensions` map registering {@link VoiceRenderer} under the
 * `chatom.voice` slug. Spread or pass directly into `provideExtensions`.
 */
export const voiceExtensions: ExtensionRegistry = {
  [VOICE_EXTENSION_SLUG]: VoiceRenderer,
};
