/**
 * Shared resolution for `chatom.image` extension nodes across Vue and React.
 */

import type { Attachment, ChatomExtensionNode } from "@axiomasoft/chatom";
import type { ImageData } from "../generated/index.js";
import { safeAttachmentUrl } from "./mediaUrl.js";

/**
 * Resolve a `chatom.image` extension node against its optional resolved state
 * and message attachments into a safe image source, alt text, and fallback label.
 */
export function resolveImageNode(
  node: ChatomExtensionNode,
  state: Record<string, unknown> | undefined,
  attachments: readonly Attachment[] | undefined,
): { src: string | undefined; alt: string; fallbackText: string } {
  const payload =
    state ??
    ((node.attrs as { data?: Record<string, unknown> } | undefined)?.data ?? {});
  const index: ImageData["attachmentIndex"] | undefined =
    typeof payload.attachmentIndex === "number"
      ? payload.attachmentIndex
      : undefined;
  const attachment =
    typeof index === "number" && Number.isInteger(index) && index >= 0
      ? attachments?.[index]
      : undefined;
  const src =
    safeAttachmentUrl(attachment?.url) ?? safeAttachmentUrl(payload.url);
  const alt =
    typeof payload.alt === "string" ? payload.alt : (attachment?.name ?? "");
  const rawFallback = node.attrs.fallbackText;
  const fallbackText =
    typeof rawFallback === "string" && rawFallback.length > 0
      ? rawFallback
      : "[image]";

  return { src, alt, fallbackText };
}
