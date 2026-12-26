import { Fragment, type ReactNode } from "react";
import { mentionActor } from "@axiomasoft/chatom";
import type { ActorRef, Attachment, ChatomExtensionNode, ChatomNode, ChatomTextNode, MessageDocument, MessageExtension } from "@axiomasoft/chatom";
import { safeLinkUrl } from "../../core/url.js";
import { useNodeRenderers } from "../plugins.js";
import { ExtensionFallbackNode, LinkCardRenderer, MentionChip, str, TextNode, UnknownNode } from "./nodes.js";

export interface ChatomContentProps {
  document: MessageDocument | null | undefined;
  nodes?: readonly MessageExtension[] | null | undefined;
  attachments?: readonly Attachment[] | null | undefined;
  channelId?: string | null | undefined;
  messageId?: string | null | undefined;
  onMentionClick?: ((actor: ActorRef) => void) | undefined;
}

/** The Vue walker contract, using escaped React children and the same depth cap. */
export function ChatomContent({ document, nodes, attachments, channelId, messageId, onMentionClick }: ChatomContentProps): ReactNode {
  const registry = { "chatom.link-card": LinkCardRenderer, ...useNodeRenderers() };

  function walk(node: ChatomNode, depth: number): ReactNode {
    if (depth > 64) return <UnknownNode node={node} />;
    const attrs = (node as { attrs?: Record<string, unknown> }).attrs ?? {};
    const content = (node as { content?: ChatomNode[] }).content;
    const children = Array.isArray(content) && content.length
      ? content.map((child, i) => <Fragment key={child.type === "extension" ? (child as ChatomExtensionNode).attrs.instanceId || i : i}>{walk(child, depth + 1)}</Fragment>)
      : undefined;
    switch (node.type) {
      case "paragraph": return <p className="chatom-paragraph">{children}</p>;
      case "text": return <TextNode text={(node as ChatomTextNode).text} marks={(node as ChatomTextNode).marks} />;
      case "mention": {
        const actor = mentionActor(attrs);
        return <MentionChip actor={actor} label={str(attrs.label) ?? (actor ? `@${actor.id}` : "")} onClick={onMentionClick} />;
      }
      case "emoji": {
        const emoji = str(attrs.emoji);
        const shortcode = str(attrs.shortcode);
        return emoji || shortcode ? <span className="chatom-emoji" role="img" aria-label={shortcode ?? emoji}>{emoji ?? `:${String(shortcode)}:`}</span> : null;
      }
      case "link": {
        const href = safeLinkUrl(attrs.href);
        return href ? <a className="chatom-link" href={href} target="_blank" rel="noopener noreferrer">{children}</a> : <span className="chatom-link chatom-link--unsafe">{children}</span>;
      }
      case "extension": {
        const extension = node as ChatomExtensionNode;
        const entry = nodes?.find((e) => e.instanceId === extension.attrs.instanceId);
        if (entry?.status === "unknown") {
          return <ExtensionFallbackNode node={{ ...extension, attrs: { ...extension.attrs, fallbackText: entry.fallbackText ?? extension.attrs.fallbackText } }} />;
        }
        const Renderer = Object.hasOwn(registry, extension.attrs.ext) ? registry[extension.attrs.ext as keyof typeof registry] : ExtensionFallbackNode;
        return <Renderer node={extension} state={{ ...extension.attrs.data, ...entry?.data }} attachments={attachments ?? []} channelId={channelId ?? ""} messageId={messageId ?? ""} instanceId={extension.attrs.instanceId} onMentionClick={onMentionClick} />;
      }
      default: return <UnknownNode node={node}>{children}</UnknownNode>;
    }
  }

  return <span className="chatom-content">{document?.content.map((node, i) => <Fragment key={node.type === "extension" ? (node as ChatomExtensionNode).attrs.instanceId || i : i}>{walk(node, 0)}</Fragment>)}</span>;
}
