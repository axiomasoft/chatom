import type { ReactNode } from "react";
import type { NodeProps } from "@axiomasoft/chatom/react";
import { resolveImageNode } from "../shared/resolveImageNode.js";
import "./style.css";

export function ImageRenderer({
  node,
  state,
  attachments,
}: NodeProps): ReactNode {
  const { src, alt, fallbackText } = resolveImageNode(node, state, attachments);
  return src ? (
    <a
      className="chatom-extension chatom-image"
      data-ext={node.attrs.ext}
      href={src}
      target="_blank"
      rel="noopener noreferrer"
    >
      <img className="chatom-image__img" src={src} alt={alt} loading="lazy" />
    </a>
  ) : (
    <span
      className="chatom-extension chatom-image chatom-image--missing"
      data-ext={node.attrs.ext}
    >
      {fallbackText}
    </span>
  );
}
