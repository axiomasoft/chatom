<script setup lang="ts">
/**
 * `ChatomContent` — the document walker.
 *
 * Renders a `MessageDocument` by walking its tree and dispatching each node's
 * `type` to a component from the node-renderer registry. This is the one
 * mechanism that draws both rich text and (later) extension nodes — one map, not
 * two.
 *
 * Resolution is deterministic and never blanks/throws:
 *   1. an `extension` node prefers a per-slug renderer registered under
 *      `attrs.ext` (e.g. `chatom.link-card`) — the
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
import { mentionActor } from "@axiomasoft/chatom";
import type {
  ActorRef,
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
  useExtensions,
  type MessageContext,
} from "./nodes.js";
import { DEFAULT_EXTENSIONS } from "./extensionDefaults.js";

const props = defineProps<{
  /** The document to render. A `null`/absent doc renders nothing. */
  doc: MessageDocument | null | undefined;
  /**
   * The message's resolved `nodes[]` companion. Each extension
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
   * The id of the channel this document's message belongs to. Threaded
   * to EXTENSION renderers (as a prop AND via `injectMessageContext`) so a stateful
   * renderer can build its `useExtensionAction(channelId, messageId, instanceId)`
   * action target without a host shim. Absent for a standalone/preview document.
   */
  channelId?: string | null | undefined;
  /**
   * The id of the message this document belongs to. Threaded alongside
   * `channelId` — see its docs.
   */
  messageId?: string | null | undefined;
}>();

const emit = defineEmits</** Bubbled up from a `mention` node when its chip is clicked. */
(event: "mention-click", actor: ActorRef) => void>();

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

const EMPTY_NODES: readonly MessageExtension[] = [];
const EMPTY_ATTACHMENTS: readonly Attachment[] = [];
const EMPTY_MAP: ReadonlyMap<string, MessageExtension> = new Map();

// Resolved extension state for the subtree, so a renderer (or `useExtensionState`)
// can resolve its own instance by `instanceId`. Kept reactive via a computed.
const extensionState = computed<readonly MessageExtension[]>(
  () => props.nodes ?? EMPTY_NODES,
);
provideExtensionState(extensionState);

// The owning message's `(channelId, messageId)` — provided for the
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
  () => props.attachments ?? EMPTY_ATTACHMENTS,
);

const resolvedById = computed<ReadonlyMap<string, MessageExtension>>(
  () => (props.nodes?.length ? new Map(props.nodes.map((entry) => [entry.instanceId, entry])) : EMPTY_MAP),
);

const onMentionClick = (actor: ActorRef): void => { emit("mention-click", actor); };

function renderChildren(node: ChatomNode, depth: number): VNode[] {
  const content = (node as { content?: unknown }).content;
  return Array.isArray(content)
    ? (content as ChatomNode[]).map((child, i) => renderNode(child, keyFor(child, i), depth))
    : [];
}

function resolve(node: ChatomNode, reg: Readonly<NodeRegistry>): Component {
  if (node.type === "extension") {
    const attrs = (node as ChatomExtensionNode).attrs;
    if (resolvedById.value.get(attrs.instanceId)?.status === "unknown") {
      return BASE_NODES.extension ?? UnknownNode;
    }
    const slug = attrs.ext && Object.hasOwn(reg, attrs.ext) ? reg[attrs.ext] : undefined;
    if (slug) return slug;
  }
  return (Object.hasOwn(reg, node.type) ? reg[node.type] : undefined) ?? reg.unknownNode ?? UnknownNode;
}

function renderNode(node: ChatomNode, key: number | string, depth: number): VNode {
  const reg = registry.value;
  if (depth > MAX_DEPTH) return h(reg.unknownNode ?? UnknownNode, { key, node });

  const childDepth = depth + 1;
  const component = resolve(node, reg);
  const attrs = (node as { attrs?: Record<string, unknown> }).attrs ?? {};

  switch (node.type) {
    case "text": {
      const text = node as ChatomTextNode;
      return h(component, { key, text: text.text, marks: text.marks });
    }
    case "mention":
      return h(component, { key, actor: mentionActor(attrs), label: attrs.label, onMentionClick });
    case "emoji":
      return h(component, { key, emoji: attrs.emoji, shortcode: attrs.shortcode });
    case "link":
      return h(component, { key, href: attrs.href }, { default: () => renderChildren(node, childDepth) });
    case "paragraph":
      return h(component, { key }, { default: () => renderChildren(node, childDepth) });
    case "extension": {
      const extAttrs = (node as ChatomExtensionNode).attrs;
      const resolved = resolvedById.value.get(extAttrs.instanceId);
      const renderedNode = resolved?.status === "unknown"
        ? { ...node, attrs: { ...extAttrs, fallbackText: resolved.fallbackText ?? extAttrs.fallbackText } }
        : node;
      return h(component, {
        key,
        node: renderedNode,
        state: resolved !== undefined ? { ...extAttrs.data, ...resolved.data } : extAttrs.data,
        attachments: attachments.value,
        channelId: messageContext.value.channelId,
        messageId: messageContext.value.messageId,
        instanceId: extAttrs.instanceId,
        onMentionClick,
      });
    }
    default:
      return h(component, { key, node }, { default: () => renderChildren(node, childDepth) });
  }
}

function keyFor(node: ChatomNode, index: number): number | string {
  return node.type === "extension" ? (node as ChatomExtensionNode).attrs.instanceId || index : index;
}

const Tree: FunctionalComponent = () =>
  Array.isArray(props.doc?.content)
    ? props.doc.content.map((node, i) => renderNode(node, keyFor(node, i), 0))
    : [];
</script>

<template>
  <span class="chatom-content"><Tree /></span>
</template>
