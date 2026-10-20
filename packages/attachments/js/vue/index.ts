import ImageRenderer from "./ImageRenderer.vue";
import MessageAttachments from "./MessageAttachments.vue";
import MessageInputAttachments from "./MessageInputAttachments.vue";
export { ImageRenderer, MessageAttachments };
export { useAttachments, type StagedAttachment, type UseAttachments } from "./useAttachments.js";

import type { Component } from "vue";
import type { ChatomPlugin } from "@axiomasoft/chatom";

/**
 * Declare this module's nodes and renderers for createChatom(). The `chatom.attachments.files` and
 * `chatom.attachments.input` renderers fill the file-list and composer slots of the core message row and composer.
 */
export function attachments(): ChatomPlugin<Component> {
  return {
    id: "chatom.attachments",
    nodes: [{ slug: "chatom.image", version: 1 }],
    renderers: {
      "chatom.image": ImageRenderer,
      "chatom.attachments.files": MessageAttachments,
      "chatom.attachments.input": MessageInputAttachments,
    },
  };
}
