/**
 * The base node renderers. `<ChatomContent>` installs these under any
 * consumer `provideNodes` overrides, so the registry always has a renderer for
 * every base node type and — critically — a guaranteed `unknownNode` fallback.
 *
 * The `extension` key holds the slug-agnostic fallback renderer (renders
 * `attrs.fallbackText`); per-slug renderers (`chatom.poll`) registered via
 * `provideExtensions` are what the walker prefers over this base. Consumers override any key via
 * `provideNodes`.
 */

import type { NodeRegistry } from "./registry.js";
import ParagraphNode from "./ParagraphNode.vue";
import TextNode from "./TextNode.vue";
import MentionNode from "./MentionNode.vue";
import LinkNode from "./LinkNode.vue";
import EmojiNode from "./EmojiNode.vue";
import ExtensionFallbackNode from "./ExtensionFallbackNode.vue";
import UnknownNode from "./UnknownNode.vue";

/** The base node-type → component map, frozen and shared. */
export const BASE_NODES: Readonly<NodeRegistry> = Object.freeze({
  paragraph: ParagraphNode,
  text: TextNode,
  mention: MentionNode,
  link: LinkNode,
  emoji: EmojiNode,
  extension: ExtensionFallbackNode,
  unknownNode: UnknownNode,
});

export {
  ParagraphNode,
  TextNode,
  MentionNode,
  LinkNode,
  EmojiNode,
  ExtensionFallbackNode,
  UnknownNode,
};
