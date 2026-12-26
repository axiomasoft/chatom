import { Fragment, type ReactNode } from "react";
import type { ActorRef, Attachment, ChatomExtensionNode, ChatomNode, ChatomTextMark } from "@axiomasoft/chatom";
import { safeHttpUrl, safeMediaUrl } from "../../core/url.js";
import { cx } from "../context.js";

/** Props every plugin renderer receives from ChatomContent. */
export interface NodeProps {
  node: ChatomExtensionNode;
  state?: Record<string, unknown> | undefined;
  attachments?: readonly Attachment[] | undefined;
  channelId?: string | undefined;
  messageId?: string | undefined;
  instanceId?: string | undefined;
  onMentionClick?: ((actor: ActorRef) => void) | undefined;
}

export const str = (v: unknown): string | undefined => (typeof v === "string" && v ? v : undefined);

export function MentionChip({
  actor,
  label,
  onClick,
}: {
  actor: ActorRef | undefined;
  label: string;
  onClick?: ((actor: ActorRef) => void) | undefined;
}): ReactNode {
  return actor
    ? <button type="button" className="chatom-mention chatom-mention--link" onClick={() => onClick?.(actor)}>{label}</button>
    : <span className="chatom-mention">{label}</span>;
}

export function TextNode({ text, marks }: { text: string; marks?: ChatomTextMark[] | undefined }): ReactNode {
  const types = (marks ?? []).map((m: unknown) => typeof m === "string" ? m : (m as { type?: string } | null)?.type);
  const cls = cx(
    types.includes("bold") && "chatom-text--bold",
    types.includes("italic") && "chatom-text--italic",
    types.includes("code") && "chatom-text--code",
  );
  return cls ? <span className={`chatom-text ${cls}`}>{text}</span> : text;
}

export function ExtensionFallbackNode({ node }: NodeProps): ReactNode {
  return <span className="chatom-extension chatom-extension--fallback" data-ext={node.attrs.ext} data-node-type="extension">{str(node.attrs.fallbackText) ?? ""}</span>;
}

export function UnknownNode({ node, children }: { node: ChatomNode; children?: ReactNode }): ReactNode {
  return <span className="chatom-unknown" data-node-type={node.type}>{str((node as { attrs?: Record<string, unknown> }).attrs?.fallbackText) ?? children ?? `[${node.type}]`}</span>;
}

export function LinkCardRenderer({ node, state }: NodeProps): ReactNode {
  const data = state ?? node.attrs.data;
  const url = safeHttpUrl(data.url);
  const image = safeMediaUrl(data.imageUrl);
  const title = typeof data.title === "string" ? data.title : node.attrs.fallbackText;
  const description = str(data.description);
  const body = <Fragment>
    {image && url && <img className="chatom-link-card__image" src={image} alt={title} loading="lazy" />}
    <span className="chatom-link-card__body">
      {title && <span className="chatom-link-card__title">{title}</span>}
      {description && <span className="chatom-link-card__description">{description}</span>}
      {url && <span className="chatom-link-card__url">{url}</span>}
    </span>
  </Fragment>;
  return url
    ? <a className="chatom-extension chatom-link-card" data-ext={node.attrs.ext} href={url} target="_blank" rel="noopener noreferrer">{body}</a>
    : <span className="chatom-extension chatom-link-card chatom-link-card--unsafe" data-ext={node.attrs.ext}>{body}</span>;
}
