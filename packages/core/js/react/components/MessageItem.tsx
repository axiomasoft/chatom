/**
 * `MessageItem` — one message row.
 *
 * Composes the avatar gutter, the author label, the mention-highlighted
 * `MessageBody`, and meta (time, edited marker, pending/failed indicator with a
 * Retry button). `own` aligns the row right; `grouped` collapses the
 * avatar/author for a run of same-author messages; a deleted message renders the
 * `MessageBody` placeholder.
 *
 * The `Avatar` and `MessageBody` sub-components are resolved from the override
 * registry, so a consumer can swap either globally without forking this row.
 *
 * Reuses the SAME `chatom-message*` class hooks as the Vue adapter (styles come
 * from `@axiomasoft/chatom/vue/style.css`). The full hover-actions menu + reaction picker
 * are deferred (see package README "Deferred").
 */

import { type ReactNode } from "react";
import type { ActorRef, StoredMessage } from "@axiomasoft/chatom";
import { formatClockTime } from "../../shared/time.js";
import { cx, useT } from "../context.js";
import type { MentionResolver } from "./mentions.js";
import { resolveComponent, useComponents } from "./registry.js";
import { Avatar as DefaultAvatar } from "./Avatar.js";
import { MessageBody as DefaultMessageBody } from "./MessageBody.js";

/** Props for {@link MessageItem}. */
export interface MessageItemProps {
  /** The message to render (may carry optimistic `_local` state). */
  message: StoredMessage;
  /** Optional extra CSS class on the root element. */
  className?: string | undefined;
  /** True when this message was sent by the acting user (aligns right). */
  own?: boolean;
  /** True when the previous row shares this author (tightens the cluster). */
  grouped?: boolean;
  /** Display name for the author; falls back to the sender id. */
  authorName?: string | undefined;
  /** Avatar image url for the author, if known. */
  authorAvatar?: string | null | undefined;
  /** Optional handle → actor resolver for `@mention` chips in the body. */
  resolveMention?: MentionResolver | undefined;
  /** Called with the local id when a failed message's retry is invoked. */
  onRetry?: ((localId: string) => void) | undefined;
  /** Called when a resolved mention chip is clicked, with the actor identifier. */
  onMentionClick?: ((actor: ActorRef) => void) | undefined;
}

/* eslint-disable react-hooks/static-components -- Registry lookup returns pre-existing component identities. */
export function MessageItem({
  message,
  className: extraClass,
  own = false,
  grouped = false,
  authorName,
  authorAvatar,
  resolveMention,
  onRetry,
  onMentionClick,
}: MessageItemProps): ReactNode {
  const registry = useComponents();
  const t = useT();
  const AvatarComponent = resolveComponent(registry, "Avatar", DefaultAvatar);
  const BodyComponent = resolveComponent(registry, "MessageBody", DefaultMessageBody);

  const { id, sender, created_at, edited_at, type } = message;
  const status = message._local?.status;
  const isAgent = (message.sender_kind ?? message.chatomorigin) === "agent";
  const isDeleted = type === "deleted";
  const displayName = authorName ?? sender.id;
  const time = formatClockTime(created_at);

  const className = cx(
    "chatom-message",
    own && "chatom-message--own",
    grouped && "chatom-message--grouped",
    status === "pending" && "chatom-message--pending",
    status === "failed" && "chatom-message--failed",
    isDeleted && "chatom-message--deleted",
    extraClass,
  );
  const agent = isAgent ? t("agent", "Agent") : "";

  return (
    <div
      className={className}
      data-testid="message"
      data-message-id={id}
      data-actor-kind={isAgent ? "agent" : "human"}
    >
      <div className="chatom-message__avatar-slot">
        {!grouped && (
          <AvatarComponent id={sender.id} name={displayName} src={authorAvatar ?? null} size="sm" />
        )}
      </div>

      <div className="chatom-message__content">
        {!grouped && !own && <span className="chatom-message__author">{displayName}</span>}

        <div className="chatom-message__bubble">
          <BodyComponent message={message} resolveMention={resolveMention} onMentionClick={onMentionClick} />
        </div>

        <div className="chatom-message__meta">
          {isAgent && <span className="chatom-message__agent" aria-label={agent}>{agent}</span>}
          {time && (
            <time className="chatom-message__time" dateTime={created_at ?? undefined}>
              {time}
            </time>
          )}
          {edited_at && !isDeleted && (
            <span className="chatom-message__edited">{t("edited", "edited")}</span>
          )}
          {status === "pending" && (
            <span className="chatom-message__indicator" aria-label={t("sending", "Sending")}>…</span>
          )}
          {status === "failed" && (
            <button type="button" className="chatom-message__retry" onClick={() => onRetry?.(id)}>
              {t("retry", "Retry")}
            </button>
          )}
        </div>
      </div>
    </div>
  );
}

/* eslint-enable react-hooks/static-components */
