/**
 * `TypingIndicator` — renders who is currently typing in the channel via
 * `useTyping`. Renders nothing when no one is typing. Override the text via the
 * `render` prop (receives the typing user ids).
 *
 * Reuses the SAME `chatom-typing` class hook as the Vue adapter.
 */

import type { ReactNode } from "react";
import type { UserId } from "@axiomasoft/chatom";
import { cx, useT } from "../context.js";
import { useTyping } from "../hooks/useTyping.js";

/** Props for {@link TypingIndicator}. */
export interface TypingIndicatorProps {
  /** The channel to observe typing for. */
  channelId: string;
  /** Optional actor-ref identifier to display name resolver. */
  nameFor?: ((userId: string) => string | undefined) | undefined;
  /** Optional extra CSS class on the root element. */
  className?: string | undefined;
  /** Override the rendered text given the typing user ids. */
  render?: ((userIds: readonly UserId[]) => ReactNode) | undefined;
}

export function TypingIndicator({
  channelId,
  nameFor,
  className,
  render,
}: TypingIndicatorProps): ReactNode {
  const { typingUserIds } = useTyping(channelId);
  const t = useT();
  if (typingUserIds.length === 0) return null;
  const names = typingUserIds.map((id) => nameFor?.(id) ?? id).join(", ");
  return (
    <div className={cx("chatom-typing", className)} aria-live="polite">
      {render ? render(typingUserIds) : `${names} ${t("typing", "typing…")}`}
    </div>
  );
}
