/**
 * Content renderer barrel (Slice 2). The document walker, the node-renderer
 * registry API, and the base node components — so a consumer can render a
 * `ChatomDocument` and override any node type via `provideNodes`.
 */

export { default as ChatomContent } from "./ChatomContent.vue";

// Node-renderer registry (mirrors the component-override registry mechanics).
export {
  provideNodes,
  useNodes,
  resolveNode,
  nodesKey,
  type NodeRegistry,
} from "./registry.js";

// Base node components + the base defaults map (override any via provideNodes).
export {
  BASE_NODES,
  ParagraphNode,
  TextNode,
  MentionNode,
  LinkNode,
  EmojiNode,
  ExtensionFallbackNode,
  UnknownNode,
} from "./defaults.js";
