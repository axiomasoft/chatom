import type { ChatomPlugin } from "@axiomasoft/chatom";
import type { NodeRenderer } from "@axiomasoft/chatom/react";
import { VoiceMessageRenderer } from "./VoiceMessageRenderer.js";
export { VoiceMessageRenderer };

export function voiceMessage(): ChatomPlugin<NodeRenderer> {
  return { id: "chatom.voice-message", nodes: [{ slug: "chatom.voice-message", version: 1 }], renderers: { "chatom.voice-message": VoiceMessageRenderer } };
}
