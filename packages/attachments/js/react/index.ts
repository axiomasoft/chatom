import type { ChatomPlugin } from "@axiomasoft/chatom";
import type { NodeRenderer } from "@axiomasoft/chatom/react";
import { ImageRenderer } from "./ImageRenderer.js";
export { ImageRenderer };

export function attachments(): ChatomPlugin<NodeRenderer> {
  return { id: "chatom.attachments", nodes: [{ slug: "chatom.image", version: 1 }], renderers: { "chatom.image": ImageRenderer } };
}
