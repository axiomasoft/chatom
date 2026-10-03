import { describe, expect, it } from "vitest";
import { attachments, ImageRenderer } from "../index.js";

describe("attachments factory", () => {
  it("declares the node version and renderer", () => {
    const plugin = attachments();
    expect(plugin.id).toBe("chatom.attachments");
    expect(plugin.nodes).toEqual([{ slug: "chatom.image", version: 1 }]);
    expect(plugin.renderers?.["chatom.image"]).toBe(ImageRenderer);
    expect(attachments()).not.toBe(plugin);
  });
});
