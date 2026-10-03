import type { ReactNode } from "react";
import type { NodeProps } from "@axiomasoft/chatom/react";
import "./style.css";

export function ImageRenderer({ node, state, attachments }: NodeProps): ReactNode {
  const data = state ?? node.attrs?.data ?? {};
  const index = data.attachmentIndex;
  const attachment = typeof index === "number" && Number.isInteger(index) && index >= 0 ? attachments?.[index] : undefined;
  const safe = (value: unknown) => typeof value === "string" && /^(https?:|mailto:)/i.test(value.trim()) ? value.trim() : undefined;
  const src = safe(attachment?.url) ?? safe(data.url);
  const alt = typeof data.alt === "string" ? data.alt : attachment?.name ?? "";
  return src
    ? <a className="chatom-extension chatom-image" data-ext={node.attrs?.ext} href={src} target="_blank" rel="noopener noreferrer"><img className="chatom-image__img" src={src} alt={alt} loading="lazy" /></a>
    : <span className="chatom-extension chatom-image chatom-image--missing" data-ext={node.attrs?.ext}>{node.attrs?.fallbackText || "[image]"}</span>;
}
