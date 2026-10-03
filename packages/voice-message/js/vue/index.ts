/**
 * `@axiomasoft/chatom-voice-message/vue` (Slice 2b) — the voice-extension-node renderer for chatom.
 *
 * Ships a single render-only Vue player for the `chatom.voice-message` extension node plus
 * a tiny helper map for `provideExtensions`. It is a THIN, RENDER-ONLY renderer
 * over the `@axiomasoft/chatom/vue` SDK: it makes NO server calls — it resolves the voice
 * attachment from the message's `attachments[]` (threaded by `ChatomContent`) and
 * plays it locally through a single `HTMLAudioElement`.
 *
 * @example
 *   import { provideExtensions } from "@axiomasoft/chatom/vue";
 *   import { voiceExtensions } from "@axiomasoft/chatom-voice-message/vue";
 *   provideExtensions(voiceExtensions);   // registers { "chatom.voice-message": VoiceMessageRenderer }
 */

import type { ExtensionRegistry } from "@axiomasoft/chatom/vue";
import VoiceMessageRenderer from "./VoiceMessageRenderer.vue";

export { VoiceMessageRenderer };

/** The slug this package renders. */
export const VOICE_EXTENSION_SLUG = "chatom.voice-message";

/**
 * A ready-made `provideExtensions` map registering {@link VoiceMessageRenderer} under the
 * `chatom.voice-message` slug. Spread or pass directly into `provideExtensions`.
 */
export const voiceExtensions: ExtensionRegistry = {
  [VOICE_EXTENSION_SLUG]: VoiceMessageRenderer,
};

import type { Component } from "vue";
import type { ChatomPlugin } from "@axiomasoft/chatom";

/** Declare this package's nodes and renderers for createChatom(). */
export function voiceMessage(): ChatomPlugin<Component> {
  return { id: "chatom.voice-message", nodes: [{ slug: "chatom.voice-message", version: 1 }], renderers: { "chatom.voice-message": VoiceMessageRenderer } };
}
