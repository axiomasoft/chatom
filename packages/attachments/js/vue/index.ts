import ImageRenderer from "./ImageRenderer.vue";
export { ImageRenderer };

import type { Component } from "vue";
import type { ChatomPlugin } from "@axiomasoft/chatom";

/** Declare this package's nodes and renderers for createChatom(). */
export function attachments(): ChatomPlugin<Component> {
  return { id: "chatom.attachments", nodes: [{ slug: "chatom.image", version: 1 }], renderers: { "chatom.image": ImageRenderer } };
}
