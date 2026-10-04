<script setup lang="ts">
/**
 * `ChatomContent` (Slice 2, plan §0.3 + §B) — the document walker.
 *
 * Renders a `MessageDocument` by walking its tree and dispatching each node's
 * `type` to a component from the node-renderer registry. This is the one
 * mechanism that draws both rich text and (later) extension nodes — one map, not
 * two.
 *
 * Resolution is deterministic and never blanks/throws:
 *   1. an `extension` node prefers a per-slug renderer registered under
 *      `attrs.ext` (e.g. `chatom.link-card`, Slice 5) — the
 *      built-in `DEFAULT_EXTENSIONS` under any consumer `provideExtensions`;
 *   2. the renderer registered for the node's `type` (`text`/`paragraph`/…);
 *   3. the base `extension` renderer (`ExtensionFallbackNode`, renders
 *      `fallbackText`) for an unregistered slug;
 *   4. the registry's `unknownNode` fallback (always present via `BASE_NODES`).
 *
 * An extension renderer additionally receives the RESOLVED instance `state`
 * (the message's `nodes[]` companion data, keyed by `instanceId`, merged
 * OVER the node's `attrs.data` snapshot) and the message `attachments[]`.
 *
 * Container nodes (`paragraph`, `link`, and any unknown node carrying `content`)
 * have their inline children walked HERE and handed to the component via its
 * default slot — recursion lives in the walker, so node components stay dumb.
 *
 * Depth is BOUNDED: a `depth` counter is threaded through the walk and a node
 * past `MAX_DEPTH` (64) is rendered via the `unknownNode`/placeholder fallback
 * WITHOUT descending into its children, so a pathologically nested document (a
 * malicious ~500-level tree) degrades to a placeholder instead of overflowing
 * the stack with a `RangeError` and blanking the whole body. Never throws.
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
  Attachment,
  MessageDocument,
  ChatomExtensionNode,
  ChatomNode,
  ChatomTextNode,
  MessageExtension,
} from "@axiomasoft/chatom";
import { useNodes, type NodeRegistry } from "./registry.js";
import { BASE_NODES, UnknownNode } from "./defaults.js";
import {
  provideExtensionState,
  provideMessageContext,
  resolveExtensionData,
  useExtensions,
  type MessageContext,
} from "./nodes.js";
import { DEFAULT_EXTENSIONS } from "./extensionDefaults.js";

const props = defineProps<{
  /** The document to render. A `null`/absent doc renders nothing. */
  doc: MessageDocument | null | undefined;
  /**
   * The message's resolved `nodes[]` companion (Slice 4). Each extension
   * node resolves its state by `instanceId`; the resolved `data` OVERRIDES the
   * node's `attrs.data` snapshot. Absent → render-only nodes draw from their own
   * snapshot.
   */
  nodes?: readonly MessageExtension[] | null | undefined;
  /**
   * The message's `attachments[]`, threaded to extension renderers that reference
   * an attachment via `attachmentIndex`.
   */
  attachments?: readonly Attachment[] | null | undefined;
  /**
   * The id of the channel this document's message belongs to (Slice 7b). Threaded
   * to EXTENSION renderers (as a prop AND via `injectMessageContext`) so a stateful
   * renderer can build its `useExtensionAction(channelId, messageId, instanceId)`
   * action target without a host shim. Absent for a standalone/preview document.
   */
  channelId?: string | null | undefined;
  /**
   * The id of the message this document belongs to (Slice 7b). Threaded alongside
   * `channelId` — see its docs.
   */
  messageId?: string | null | undefined;
}>();

const emit = defineEmits</** Bubbled up from a `mention` node when its chip is clicked. */
(event: "mention-click", userId: string) => void>();

/**
 * Maximum nesting depth the walker descends. A node deeper than this renders via
 * the placeholder fallback without recursing, so a pathologically nested tree
 * cannot overflow the JS stack (RangeError → blank body). 64 is far above any
 * legitimate rich-text nesting yet well under the engine's ~stack limit; the
 * server's `json_decode` 512 ceiling is above this, so the cap binds first.
 */
const MAX_DEPTH = 64;

// The effective registry: consumer `provideNodes` overrides shallow-merged OVER
// the base defaults, so every base type (and `unknownNode`) is always present
// while a consumer-provided key wins. Extension-slug renderers
// (`DEFAULT_EXTENSIONS` under any `provideExtensions` overrides) join the SAME
// map under the same precedence — the walker's `attrs.ext` lookup picks them up
// with no fork. `provideNodes` keys still win over an extension slug if they
// collide (the node-type map is the outer authority).
const provided = useNodes();
const providedExtensions = useExtensions();
const registry = computed<Readonly<NodeRegistry>>(() => ({
  ...BASE_NODES,
  ...DEFAULT_EXTENSIONS,
  ...providedExtensions,
  ...provided,
}));

// Resolved extension state for the subtree, so a renderer (or `useExtensionState`)
// can resolve its own instance by `instanceId`. Kept reactive via a computed.
const extensionState = computed<readonly MessageExtension[]>(
  () => props.nodes ?? [],
);
provideExtensionState(extensionState);

// The owning message's `(channelId, messageId)` (Slice 7b) — provided for the
// subtree so a stateful extension renderer (or `useExtensionAction`) can resolve
// its action target via `injectMessageContext()` without prop-drilling through the
// recursion. Extension renderers ALSO receive the ids as props (see below); both
// paths read the same source. Reactive so swapping the host message stays live.
const messageContext = computed<MessageContext>(() => ({
  channelId: props.channelId ?? "",
  messageId: props.messageId ?? "",
}));
provideMessageContext(messageContext);

const attachments = computed<readonly Attachment[]>(
  () => props.attachments ?? [],
);

/** Read a node's optional `content` children, if it is a container. */
function childrenOf(node: ChatomNode): ChatomNode[] | undefined {
  const content = (node as { content?: unknown }).content;
  return Array.isArray(content) ? (content as ChatomNode[]) : undefined;
}

/** The walked children of a container node, as a slot-renderable VNode list. */
function renderChildren(node: ChatomNode, depth: number): VNode[] {
  return (childrenOf(node) ?? []).map((child, i) =>
    renderNode(child, keyFor(child, i), depth),
  );
}

/** Resolve a node's renderer; an extension prefers its per-slug renderer. */
function resolve(node: ChatomNode, reg: Readonly<NodeRegistry>): Component {
  if (node.type === "extension") {
    const attrs = (node as ChatomExtensionNode).attrs;
    if (props.nodes?.some((entry) => entry.instanceId === attrs.instanceId && entry.status === "unknown")) {
      return required(BASE_NODES.extension);
    }
    const ext = (node as ChatomExtensionNode).attrs.ext;
    const slugRenderer = ext && Object.hasOwn(reg, ext) ? reg[ext] : undefined;
    if (slugRenderer) {
      return slugRenderer;
    }
  }
  return (Object.hasOwn(reg, node.type) ? reg[node.type] : undefined) ?? reg.unknownNode ?? UnknownNode;
}

/**
 * Render one node to a VNode, shaping props per node type and recursing. `depth`
 * is the node's nesting level; once it exceeds `MAX_DEPTH` the node renders via
 * the placeholder fallback WITHOUT descending into its children — the recursion
 * stops, so a pathologically deep tree degrades gracefully instead of throwing.
 */
function renderNode(node: ChatomNode, key: number | string, depth: number): VNode {
  const reg = registry.value;

  // Depth guard: past the cap, render the node via the guaranteed fallback and
  // do NOT recurse into its children. Never throw, never blank.
  if (depth > MAX_DEPTH) {
    const fallback = reg.unknownNode ?? UnknownNode;
    return h(fallback, { key, node });
  }

  const childDepth = depth + 1;
  const component = resolve(node, reg);
  const onMention = {
    onMentionClick: (id: string) => { emit("mention-click", id); },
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
        { default: () => renderChildren(node, childDepth) },
      );
    }
    case "paragraph": {
      return h(
        component,
        { key },
        { default: () => renderChildren(node, childDepth) },
      );
    }
    case "extension": {
      // Per-slug renderer (Slice 5) or the base extension fallback — both take
      // the whole node. The renderer also receives the RESOLVED instance `state`
      // (resolved `nodes[]` data merged OVER the node snapshot by
      // `instanceId`) and the message `attachments[]` (for attachment-backed
      // kinds). `mention-click` is forwarded for renderers that emit it.
      //
      // Slice 7b: a STATEFUL renderer also gets the message context as props —
      // `channelId`/`messageId` (from this document's host message) alongside the
      // node's `instanceId`. With those three it can build its
      // `useExtensionAction(channelId, messageId, instanceId)` target with no host
      // shim. The same ids are available via `injectMessageContext()`; we pass
      // props ONLY to extension renderers (not base nodes) to keep their props
      // clean. The base ExtensionFallbackNode simply ignores the extra props.
      const attrs = (node as ChatomExtensionNode).attrs;
      const resolved = props.nodes?.find((entry) => entry.instanceId === attrs.instanceId);
      const renderedNode = resolved?.status === "unknown"
        ? { ...node, attrs: { ...attrs, fallbackText: resolved.fallbackText ?? attrs.fallbackText } }
        : node;
      const state = resolveExtensionData(
        attrs.instanceId,
        attrs.data,
        props.nodes,
      );
      return h(component, {
        key,
        node: renderedNode,
        state,
        attachments: attachments.value,
        channelId: messageContext.value.channelId,
        messageId: messageContext.value.messageId,
        instanceId: attrs.instanceId,
        ...onMention,
      });
    }
    default: {
      // Unknown node — hand the whole node to the fallback and walk any children
      // (so an unknown CONTAINER still shows its readable inline content).
      return h(
        component,
        { key, node },
        { default: () => renderChildren(node, childDepth) },
      );
    }
  }
}

/**
 * A stable VNode key: an extension node's `attrs.instanceId` is stable across
 * re-renders, so prefer it where present. Otherwise the array index is fine —
 * the document is rendered immutably (no reordering/insertion mid-list), so the
 * index is a stable identity for the lifetime of a given render.
 */
function keyFor(node: ChatomNode, index: number): number | string {
  if (node.type === "extension") {
    const instanceId = (node as ChatomExtensionNode).attrs.instanceId;
    if (typeof instanceId === "string" && instanceId.length > 0) {
      return instanceId;
    }
  }
  return index;
}

// A functional wrapper so the template can render the VNode list directly.
const Tree: FunctionalComponent = () => {
  const doc = props.doc;
  if (!doc || !Array.isArray(doc.content)) {
    return [];
  }
  return doc.content.map((node, i) => renderNode(node, keyFor(node, i), 0));
};

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
</script>

<template>
  <span class="chatom-content"><Tree /></span>
</template>
