import type { ImageData } from "../generated/index.js";
import type { ReactNode } from "react";
import type { NodeProps } from "@axiomasoft/chatom/react";
import "./style.css";

export function ImageRenderer({
  node,
  state,
  attachments,
}: NodeProps): ReactNode {
  const data = state ?? node.attrs.data;
  const index: ImageData["attachmentIndex"] | undefined =
    typeof data.attachmentIndex === "number" ? data.attachmentIndex : undefined;
  const attachment =
    typeof index === "number" && Number.isInteger(index) && index >= 0
      ? attachments?.[index]
      : undefined;
  const safe = (value: unknown) => {
    const raw = typeof value === "string" ? value.trim() : "";
    return raw !== "" && !/[\u0000-\u001F\u007F]/.test(raw) && /^https?:\/\/\S/i.test(raw)
      ? raw
      : undefined;
  };
  const src = safe(attachment?.url) ?? safe(data.url);
  const alt =
    typeof data.alt === "string" ? data.alt : (attachment?.name ?? "");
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
      {node.attrs.fallbackText || "[image]"}
    </span>
  );
}
