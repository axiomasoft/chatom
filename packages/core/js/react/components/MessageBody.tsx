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

import { Fragment, type ReactNode } from "react";
import type { ActorRef, StoredMessage } from "@axiomasoft/chatom";
import { useT } from "../context.js";
import { ChatomContent } from "../content/ChatomContent.js";
import { MentionChip } from "../content/nodes.js";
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
  const t = useT();
  if (message.type === "deleted") {
    return <span className="chatom-message__deleted">{t("messageDeleted", "Message deleted")}</span>;
  }

  if (message.content != null && Array.isArray(message.content.content)) {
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
      {parseMentions(message.body, resolveMention ?? {}).map((segment, i) =>
        segment.kind === "mention"
          ? <MentionChip key={i} actor={segment.actor} label={segment.label} onClick={onMentionClick} />
          : <Fragment key={i}>{segment.text}</Fragment>,
      )}
    </span>
  );
}
