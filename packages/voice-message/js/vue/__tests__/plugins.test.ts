import { describe, expect, it } from "vitest";
import { voiceMessage, VoiceMessageRenderer } from "../index.js";

describe("voiceMessage factory", () => {
  it("declares the node version and renderer", () => {
    const plugin = voiceMessage();
    expect(plugin.id).toBe("chatom.voice-message");
    expect(plugin.nodes).toEqual([{ slug: "chatom.voice-message", version: 1 }]);
    expect(plugin.renderers?.["chatom.voice-message"]).toBe(VoiceMessageRenderer);
    expect(voiceMessage()).not.toBe(plugin);
  });
});
