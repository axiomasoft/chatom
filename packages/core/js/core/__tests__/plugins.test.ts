import { describe, expect, it } from "vitest";
import { ChatomRegistryError, RendererRegistry } from "../plugins.js";

describe("RendererRegistry", () => {
  it("rejects accidental replacement and gives consumers immutable snapshots", () => {
    const initial = { poll: "Poll", missing: undefined };
    const registry = new RendererRegistry(initial);
    const first = registry.freeze();
    expect(first).toEqual({ poll: "Poll" });
    expect(Object.isFrozen(first)).toBe(true);
    expect(() => { registry.register("poll", "NewPoll"); }).toThrow(ChatomRegistryError);
    expect(() => { registry.register("poll", "NewPoll"); }).toThrow('Renderer already registered for "poll"');
    registry.register("poll", "NewPoll", { replace: true });
    registry.register("voice-message", "Voice");
    expect(first).toEqual({ poll: "Poll" });
    expect(registry.freeze()).toEqual({ poll: "NewPoll", "voice-message": "Voice" });
    expect(initial.poll).toBe("Poll");
    expect(new RendererRegistry<string>().freeze()).toEqual({});
  });
});
