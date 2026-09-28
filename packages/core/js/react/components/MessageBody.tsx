/**
 * `MessageBody` (U4b) — renders a message's text with `@mention` highlighting.
 *
 * The body is parsed into text/mention SEGMENTS (see `mentions.ts`) and each
 * segment is rendered as a React text node, so the body is always escaped by
 * React — there is no `dangerouslySetInnerHTML` and therefore no injection
 * surface. A resolved mention becomes a `<button>` chip that calls
 * `onMentionClick` with the actor identifier; an unresolved one is a non-interactive
 * chip. A deleted message renders a muted placeholder.
 *
 * Reuses the SAME `chatom-message__*` / `chatom-mention*` class hooks as the Vue
 * adapter. Override the whole renderer via the `MessageBody` registry key.
 */

import { Fragment, useMemo, type ReactNode } from "react";
import type { StoredMessage } from "@axiomasoft/chatom";
import { parseMentions, type MentionResolver } from "./mentions.js";

/** Props for {@link MessageBody}. */
export interface MessageBodyProps {
  /** The message whose body to render. */
  message: StoredMessage;
  /** Optional handle → actor resolver for mention chips. */
  resolveMention?: MentionResolver | undefined;
  /** Called when a resolved mention chip is clicked, with the actor identifier. */
  onMentionClick?: ((userId: string) => void) | undefined;
}

export function MessageBody({
  message,
  resolveMention,
  onMentionClick,
}: MessageBodyProps): ReactNode {
  const isDeleted = message.type === "deleted";
  const segments = useMemo(
    () => parseMentions(message.body, resolveMention ?? {}),
    [message.body, resolveMention],
  );

  if (isDeleted) {
    return <span className="chatom-message__deleted">Message deleted</span>;
  }

  return (
    <span className="chatom-message__body">
      {segments.map((segment, i) => {
        if (segment.kind === "mention" && segment.userId !== undefined) {
          const userId = segment.userId;
          return (
            <button
              key={i}
              type="button"
              className="chatom-mention chatom-mention--link"
              onClick={() => onMentionClick?.(userId)}
            >
              {segment.label}
            </button>
          );
        }
        if (segment.kind === "mention") {
          return (
            <span key={i} className="chatom-mention">
              {segment.label}
            </span>
          );
        }
        return <Fragment key={i}>{segment.text}</Fragment>;
      })}
    </span>
  );
}
