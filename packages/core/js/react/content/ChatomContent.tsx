import { Fragment, memo, useMemo, type ReactNode } from "react";
import { mentionActor } from "@axiomasoft/chatom";
import type { ActorRef, Attachment, ChatomExtensionNode, ChatomNode, ChatomTextNode, MessageDocument, MessageExtension } from "@axiomasoft/chatom";
import { safeLinkUrl } from "../../core/url.js";
import { useNodeRenderers } from "../plugins.js";
import { ExtensionFallbackNode, LinkCardRenderer, MentionChip, str, TextNode, UnknownNode } from "./nodes.js";

const EMPTY_MAP: ReadonlyMap<string, MessageExtension> = new Map();
const EMPTY_ATTACHMENTS: readonly Attachment[] = [];

export interface ChatomContentProps {
  document: MessageDocument | null | undefined;
  nodes?: readonly MessageExtension[] | null | undefined;
  attachments?: readonly Attachment[] | null | undefined;
  channelId?: string | null | undefined;
  messageId?: string | null | undefined;
  onMentionClick?: ((actor: ActorRef) => void) | undefined;
}

const Content = memo(function Content({ document, nodes, attachments, channelId, messageId, onMentionClick }: ChatomContentProps): ReactNode {
  const renderers = useNodeRenderers();
  const resolved = useMemo(() => (nodes?.length ? new Map(nodes.map((e) => [e.instanceId, e])) : EMPTY_MAP), [nodes]);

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
        return emoji || shortcode ? <span className="chatom-emoji" role="img" aria-label={shortcode ?? emoji}>{emoji ?? `:${shortcode ?? ""}:`}</span> : null;
      }
      case "link": {
        const href = safeLinkUrl(attrs.href);
        return href ? <a className="chatom-link" href={href} target="_blank" rel="noopener noreferrer">{children}</a> : <span className="chatom-link chatom-link--unsafe">{children}</span>;
      }
      case "extension": {
        const extension = node as ChatomExtensionNode;
        const { ext, instanceId, data, fallbackText } = extension.attrs;
        const entry = resolved.get(instanceId);
        if (entry?.status === "unknown") {
          return <ExtensionFallbackNode node={{ ...extension, attrs: { ...extension.attrs, fallbackText: entry.fallbackText ?? fallbackText } }} />;
        }
        const Renderer = (Object.hasOwn(renderers, ext) ? renderers[ext] : ext === "chatom.link-card" ? LinkCardRenderer : undefined) ?? ExtensionFallbackNode;
        return <Renderer node={extension} state={entry ? { ...data, ...entry.data } : data} attachments={attachments ?? EMPTY_ATTACHMENTS} channelId={channelId ?? ""} messageId={messageId ?? ""} instanceId={instanceId} onMentionClick={onMentionClick} />;
      }
      default: return <UnknownNode node={node}>{children}</UnknownNode>;
    }
  }

  return <span className="chatom-content">{document?.content.map((node, i) => <Fragment key={node.type === "extension" ? (node as ChatomExtensionNode).attrs.instanceId || i : i}>{walk(node, 0)}</Fragment>)}</span>;
});

/** The Vue walker contract, using escaped React children and the same depth cap. */
export function ChatomContent(props: ChatomContentProps): ReactNode {
  return <Content {...props} />;
}
