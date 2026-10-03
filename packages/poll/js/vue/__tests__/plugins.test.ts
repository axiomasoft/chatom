import { describe, expect, it } from "vitest";
import { poll, PollRenderer } from "../index.js";

describe("poll factory", () => {
  it("declares the node version and renderer", () => {
    const plugin = poll();
    expect(plugin.id).toBe("chatom.poll");
    expect(plugin.nodes).toEqual([{ slug: "chatom.poll", version: 1 }]);
    expect(plugin.renderers?.["chatom.poll"]).toBe(PollRenderer);
    expect(poll()).not.toBe(plugin);
  });
});
