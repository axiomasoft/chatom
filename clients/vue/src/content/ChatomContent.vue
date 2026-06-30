<script setup lang="ts">
/**
 * `ChatomContent` (Slice 2, plan §0.3 + §B) — the document walker.
 *
 * Renders a `ChatomDocument` by walking its tree and dispatching each node's
 * `type` to a component from the node-renderer registry. This is the one
 * mechanism that draws both rich text and (later) extension nodes — one map, not
 * two.
 *
 * Resolution is deterministic and never blanks/throws:
 *   1. an `extension` node prefers a per-slug renderer registered under
 *      `attrs.ext` (e.g. `chatom.poll`, Slice 5); none exist yet so it falls to…
 *   2. the renderer registered for the node's `type` (`text`/`paragraph`/…);
 *   3. the registry's `unknownNode` fallback (always present via `BASE_NODES`).
 *
 * Container nodes (`paragraph`, `link`, and any unknown node carrying `content`)
 * have their inline children walked HERE and handed to the component via its
 * default slot — recursion lives in the walker, so node components stay dumb.
 *
 * No `v-html`: every leaf renders through an auto-escaping component (TextNode,
 * MentionNode, …), exactly as the old MessageBody did.
 */
import {
  computed,
  h,
  type Component,
  type FunctionalComponent,
  type VNode,
} from "vue";
import type {
  ChatomDocument,
  ChatomExtensionNode,
  ChatomNode,
  ChatomTextNode,
} from "@chatom/client";
import { useNodes, type NodeRegistry } from "./registry.js";
import { BASE_NODES, UnknownNode } from "./defaults.js";

const props = defineProps<{
  /** The document to render. A `null`/absent doc renders nothing. */
  doc: ChatomDocument | null | undefined;
}>();

const emit = defineEmits<{
  /** Bubbled up from a `mention` node when its chip is clicked. */
  (event: "mention-click", userId: string): void;
}>();

// The effective registry: consumer `provideNodes` overrides shallow-merged OVER
// the base defaults, so every base type (and `unknownNode`) is always present
// while a consumer-provided key wins.
const provided = useNodes();
const registry = computed<Readonly<NodeRegistry>>(() => ({
  ...BASE_NODES,
  ...provided,
}));

/** Read a node's optional `content` children, if it is a container. */
function childrenOf(node: ChatomNode): ChatomNode[] | undefined {
  const content = (node as { content?: unknown }).content;
  return Array.isArray(content) ? (content as ChatomNode[]) : undefined;
}

/** The walked children of a container node, as a slot-renderable VNode list. */
function renderChildren(node: ChatomNode): VNode[] {
  return (childrenOf(node) ?? []).map((child, i) => renderNode(child, i));
}

/** Resolve a node's renderer; an extension prefers its per-slug renderer. */
function resolve(node: ChatomNode, reg: Readonly<NodeRegistry>): Component {
  if (node.type === "extension") {
    const ext = (node as ChatomExtensionNode).attrs?.ext;
    const slugRenderer = ext ? reg[ext] : undefined;
    if (slugRenderer) {
      return slugRenderer;
    }
  }
  return reg[node.type] ?? reg.unknownNode ?? UnknownNode;
}

/** Render one node to a VNode, shaping props per node type and recursing. */
function renderNode(node: ChatomNode, key: number): VNode {
  const reg = registry.value;
  const component = resolve(node, reg);
  const onMention = {
    onMentionClick: (id: string) => emit("mention-click", id),
  };

  switch (node.type) {
    case "text": {
      const text = node as ChatomTextNode;
      return h(component, { key, text: text.text, marks: text.marks });
    }
    case "mention": {
      const attrs = (node as { attrs?: Record<string, unknown> }).attrs ?? {};
      return h(component, {
        key,
        userId: attrs.userId,
        label: attrs.label,
        ...onMention,
      });
    }
    case "emoji": {
      const attrs = (node as { attrs?: Record<string, unknown> }).attrs ?? {};
      return h(component, {
        key,
        emoji: attrs.emoji,
        shortcode: attrs.shortcode,
      });
    }
    case "link": {
      const attrs = (node as { attrs?: Record<string, unknown> }).attrs ?? {};
      return h(
        component,
        { key, href: attrs.href },
        { default: () => renderChildren(node) },
      );
    }
    case "paragraph": {
      return h(component, { key }, { default: () => renderChildren(node) });
    }
    case "extension": {
      // Per-slug renderer (Slice 5) or the base extension fallback — both take
      // the whole node; `mention-click` is forwarded for renderers that emit it.
      return h(component, { key, node, ...onMention });
    }
    default: {
      // Unknown node — hand the whole node to the fallback and walk any children
      // (so an unknown CONTAINER still shows its readable inline content).
      return h(
        component,
        { key, node },
        { default: () => renderChildren(node) },
      );
    }
  }
}

// A functional wrapper so the template can render the VNode list directly.
const Tree: FunctionalComponent = () => {
  const doc = props.doc;
  if (!doc || !Array.isArray(doc.content)) {
    return [];
  }
  return doc.content.map((node, i) => renderNode(node, i));
};
</script>

<template>
  <span class="chatom-content"><Tree /></span>
</template>
