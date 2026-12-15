/**
 * `MessageBody` — renders a message's text with `@mention` highlighting.
 *
 * The body is parsed into text/mention SEGMENTS (see `mentions.ts`) and each
 * segment is rendered as a React text node, so the body is always escaped by
 * React — there is no `dangerouslySetInnerHTML` and therefore no injection
 * surface. A resolved mention becomes a `<button>` chip that calls
 * `onMentionClick` with the mentioned ActorRef; an unresolved one is a non-interactive
 * chip. A deleted message renders a muted placeholder.
 *
 * Reuses the SAME `chatom-message__*` / `chatom-mention*` class hooks as the Vue
 * adapter. Override the whole renderer via the `MessageBody` registry key.
 */

import { Fragment, useMemo, type ReactNode } from "react";
import type { ActorRef, StoredMessage } from "@axiomasoft/chatom";
import { ChatomContent } from "../content/ChatomContent.js";
import { parseMentions, type MentionResolver } from "./mentions.js";

/** Props for {@link MessageBody}. */
export interface MessageBodyProps {
  /** The message whose body to render. */
  message: StoredMessage;
  /** Optional handle → actor resolver for mention chips. */
  resolveMention?: MentionResolver | undefined;
  /** Called when a resolved mention chip is clicked, with the actor identifier. */
  onMentionClick?: ((actor: ActorRef) => void) | undefined;
}

export function MessageBody({
  message,
  resolveMention,
  onMentionClick,
}: MessageBodyProps): ReactNode {
  const isDeleted = message.type === "deleted";
  const hasDocument =
    message.content != null && Array.isArray(message.content.content);
  const segments = useMemo(
    () => (hasDocument ? [] : parseMentions(message.body, resolveMention ?? {})),
    [hasDocument, message.body, resolveMention],
  );

  if (isDeleted) {
    return <span className="chatom-message__deleted">Message deleted</span>;
  }

  if (hasDocument) {
    return (
      <span className="chatom-message__body">
        <ChatomContent
          document={message.content}
          nodes={message.nodes}
          attachments={message.attachments}
          channelId={message.channel_id}
          messageId={message.id}
          onMentionClick={onMentionClick}
        />
      </span>
    );
  }

  return (
    <span className="chatom-message__body">
      {segments.map((segment, i) => {
        if (segment.kind === "mention" && segment.actor !== undefined) {
          const actor = segment.actor;
          return (
            <button
              key={i}
              type="button"
              className="chatom-mention chatom-mention--link"
              onClick={() => onMentionClick?.(actor)}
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
