/**
 * `TypingIndicator` (U3) — renders who is currently typing in the channel via
 * `useTyping`. Renders nothing when no one is typing. Override the text via the
 * `render` prop (receives the typing user ids).
 *
 * Reuses the SAME `chatom-typing` class hook as the Vue adapter.
 */

import type { ReactNode } from "react";
import type { UserId } from "@axiomasoft/chatom";
import { useTyping } from "../hooks/useTyping.js";

/** Props for {@link TypingIndicator}. */
export interface TypingIndicatorProps {
  /** The channel to observe typing for. */
  channelId: string;
  /** Override the rendered text given the typing user ids. */
  render?: ((userIds: readonly UserId[]) => ReactNode) | undefined;
}

export function TypingIndicator({
  channelId,
  render,
}: TypingIndicatorProps): ReactNode {
  const { typingUserIds } = useTyping(channelId);
  if (typingUserIds.length === 0) {
    return null;
  }
  return (
    <div className="chatom-typing" aria-live="polite">
      {render ? render(typingUserIds) : `${typingUserIds.join(", ")} typing…`}
    </div>
  );
}
