import type { ReactNode } from "react";
import type { Attachment, ChatomExtensionNode, ChatomNode, ChatomTextMark } from "@axiomasoft/chatom";

/** Props every plugin renderer receives from ChatomContent. */
export interface NodeProps {
  node: ChatomExtensionNode;
  state?: Record<string, unknown> | undefined;
  attachments?: readonly Attachment[] | undefined;
  channelId?: string | undefined;
  messageId?: string | undefined;
  instanceId?: string | undefined;
  onMentionClick?: ((userId: string) => void) | undefined;
}

export function safeHref(value: unknown): string | undefined {
  const href = typeof value === "string" ? value.trim() : "";
  return /^(https?:|mailto:)/i.test(href) ? href : undefined;
}

export function TextNode({ text, marks }: { text: string; marks?: ChatomTextMark[] | undefined }): ReactNode {
  const types = (marks ?? []).map((mark: unknown) => typeof mark === "string" ? mark : (mark as { type?: string } | null)?.type);
  const classes = ["bold", "italic", "code"].filter((type) => types.includes(type));
  return classes.length > 0
    ? <span className={`chatom-text ${classes.map((type) => `chatom-text--${type}`).join(" ")}`}>{text}</span>
    : text;
}

export function ExtensionFallbackNode({ node }: NodeProps): ReactNode {
  const text = node.attrs?.fallbackText;
  return <span className="chatom-extension chatom-extension--fallback" data-ext={node.attrs?.ext} data-node-type="extension">{typeof text === "string" ? text : ""}</span>;
}

export function UnknownNode({ node, children }: { node: ChatomNode; children?: ReactNode }): ReactNode {
  const text = (node as { attrs?: Record<string, unknown> }).attrs?.fallbackText;
  return <span className="chatom-unknown" data-node-type={node.type}>{typeof text === "string" && text ? text : children ?? `[${node.type}]`}</span>;
}

export function LinkCardRenderer({ node, state }: NodeProps): ReactNode {
  const data = state ?? node.attrs?.data ?? {};
  const url = safeHref(data.url);
  const image = safeHref(data.imageUrl);
  const title = typeof data.title === "string" ? data.title : node.attrs?.fallbackText;
  const description = typeof data.description === "string" ? data.description : undefined;
  const body = <>
    {image && url && <img className="chatom-link-card__image" src={image} alt={title ?? ""} loading="lazy" />}
    <span className="chatom-link-card__body">
      {title && <span className="chatom-link-card__title">{title}</span>}
      {description && <span className="chatom-link-card__description">{description}</span>}
      {url && <span className="chatom-link-card__url">{url}</span>}
    </span>
  </>;
  return url
    ? <a className="chatom-extension chatom-link-card" data-ext={node.attrs?.ext} href={url} target="_blank" rel="noopener noreferrer">{body}</a>
    : <span className="chatom-extension chatom-link-card chatom-link-card--unsafe" data-ext={node.attrs?.ext}>{body}</span>;
}
