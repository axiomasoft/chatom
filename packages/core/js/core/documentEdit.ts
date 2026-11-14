import type { ChatomNode, MessageDocument } from "./types.js";
import { mentionActor } from "./mentions.js";

interface Span {
  node?: ChatomNode;
  start: number;
  end: number;
}

/**
 * The plain-text editor can change text while retaining marks and structured nodes.
 * A change touching an atomic node or a block boundary needs a rich-text editor;
 * rejecting that change is preferable to silently discarding the document.
 */
export function editDocumentText(document: MessageDocument, previousBody: string, body: string): MessageDocument {
  const { text, spans } = projection(document);
  if (text !== previousBody) throw new Error("This document requires a rich-text editor.");
  if (text === body) return document;
  let start = 0;
  while (start < text.length && start < body.length && text[start] === body[start]) start += 1;
  let end = text.length;
  let nextEnd = body.length;
  while (end > start && nextEnd > start && text[end - 1] === body[nextEnd - 1]) {
    end -= 1;
    nextEnd -= 1;
  }
  const affected = spans.filter((span) => span.start < end && span.end > start);
  if (affected.some((span) => span.node === undefined)) throw new Error("This change requires a rich-text editor.");
  const first = affected.find((span) => span.node !== undefined)
    ?? spans.find((span) => span.node !== undefined && span.start <= start && span.end >= start);
  if (first?.node === undefined) throw new Error("This change requires a rich-text editor.");
  const changes = new Map<ChatomNode, string>();
  for (const span of affected.length > 0 ? affected : [first]) {
    const node = span.node;
    if (node === undefined || typeof node.text !== "string") continue;
    const from = Math.max(0, start - span.start);
    const to = Math.max(from, Math.min(node.text.length, end - span.start));
    changes.set(node, node.text.slice(0, from) + (span === first ? body.slice(start, nextEnd) : "") + node.text.slice(to));
  }
  const rewrite = (node: ChatomNode): ChatomNode => {
    const changed = changes.get(node);
    if (changed !== undefined) return { ...node, text: changed };
    const children = childrenOf(node);
    return children === undefined ? node : { ...node, content: children.map(rewrite) };
  };
  const edited: MessageDocument = { ...document, content: document.content.map(rewrite) };
  if (projection(edited).text !== body) throw new Error("This change requires a rich-text editor.");
  return edited;
}

function childrenOf(node: ChatomNode): ChatomNode[] | undefined {
  return Array.isArray(node.content) ? node.content as ChatomNode[] : undefined;
}

/** Mirrors the server's PlainTextRenderer without treating atomic fallbacks as editable text. */
function projection(document: MessageDocument): { text: string; spans: Span[] } {
  let text = "";
  const spans: Span[] = [];
  const append = (value: string, node?: ChatomNode) => {
    spans.push({ ...(node === undefined ? {} : { node }), start: text.length, end: text.length + value.length });
    text += value;
  };
  const inline = (node: ChatomNode, depth: number): void => {
    if (depth > 64) throw new Error("This document requires a rich-text editor.");
    const attrs: Record<string, unknown> = "attrs" in node && typeof node.attrs === "object" && node.attrs !== null ? node.attrs as Record<string, unknown> : {};
    switch (node.type) {
      case "text": append(typeof node.text === "string" ? node.text : "", node); return;
      case "mention": append(typeof attrs.label === "string" && attrs.label !== "" ? attrs.label : `@${mentionActor(attrs)?.id ?? ""}`); return;
      case "emoji": append(typeof attrs.emoji === "string" && attrs.emoji !== "" ? attrs.emoji : typeof attrs.shortcode === "string" && attrs.shortcode !== "" ? `:${attrs.shortcode}:` : ""); return;
      case "extension": append(typeof attrs.fallbackText === "string" ? attrs.fallbackText : ""); return;
      default: for (const child of childrenOf(node) ?? []) inline(child, depth + 1);
    }
  };
  for (const block of document.content) {
    const before = text.length;
    const count = spans.length;
    if (before > 0) append("\n\n");
    const blockStart = text.length;
    if (block.type === "extension") inline(block, 0);
    else for (const node of childrenOf(block) ?? []) inline(node, 0);
    if (text.length === blockStart) {
      text = text.slice(0, before);
      spans.length = count;
    }
  }
  const leading = text.length - text.trimStart().length;
  return {
    text: text.trim(),
    spans: spans.map((span) => ({ ...span, start: span.start - leading, end: span.end - leading })),
  };
}
