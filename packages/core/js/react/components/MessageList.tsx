/**
 * `MessageList` (styled like the Vue adapter) — renders the channel's
 * messages from `useMessages`, keyed by id. The store keeps messages
 * newest-first; we render oldest-at-top (chat convention) by reversing for
 * display only. A `loadMore` trigger pulls the next older page; the list
 * auto-scrolls to the bottom when new messages arrive.
 *
 * Display affordances are computed here (not in the store): per-day date
 * dividers, author grouping (consecutive messages from the same sender), and an
 * `own`/other split derived from the acting actor identifier on the chat facade.
 *
 * The message row is a registry override point (`Message`). A `renderMessage`
 * prop overrides the row at THIS call site (the React analog of Vue's `#message`
 * slot) and wins over the registry. Reuses the SAME `chatom-message-list*` /
 * `chatom-date-divider` class hooks as the Vue adapter.
 */

import { useLayoutEffect, useRef, type ReactNode } from "react";
import type { ActorRef, StoredMessage } from "@axiomasoft/chatom";
import { dayKey } from "../../shared/time.js";
import { formatDayValue } from "../../shared/i18n.js";
import { useMessages } from "../hooks/useMessages.js";
import { cx, useChatom, useT } from "../context.js";
import type { MentionResolver } from "./mentions.js";
import {
  resolveComponent,
  useComponents,
} from "./registry.js";
import {
  MessageItem as DefaultMessageItem,
  type MessageItemProps,
} from "./MessageItem.js";

/** The data a `renderMessage` override receives. */
export interface MessageRowRenderProps {
  message: StoredMessage;
  own: boolean;
  grouped: boolean;
  retry: (localId: string) => void;
}

/** Props for {@link MessageList}. */
export interface MessageListProps {
  /** The channel whose history to render. */
  channelId: string;
  /** Optional extra CSS class on the root element. */
  className?: string | undefined;
  /** Map an author id → display name for the default message row. */
  nameFor?: ((userId: string, actor: ActorRef) => string | undefined) | undefined;
  /** Map an author id → avatar url for the default message row. */
  avatarFor?: ((userId: string, actor: ActorRef) => string | null | undefined) | undefined;
  /** Handle → actor resolver passed to the message body for `@mention` chips. */
  resolveMention?: MentionResolver | undefined;
  /** Called with the local id when a failed message's retry is invoked. */
  onRetry?: ((localId: string) => void) | undefined;
  /** Called when a mention chip is clicked, with the mentioned ActorRef. */
  onMentionClick?: ((actor: ActorRef) => void) | undefined;
  /** Override a single row at this call site (wins over the registry). */
  renderMessage?: ((props: MessageRowRenderProps) => ReactNode) | undefined;
  /** Override the empty state. */
  renderEmpty?: (() => ReactNode) | undefined;
  /** Override the load-more trigger. */
  renderLoadMore?: ((props: { loadMore: () => Promise<boolean>; loading: boolean }) => ReactNode) | undefined;
}

/* eslint-disable react-hooks/static-components -- Registry lookup returns pre-existing component identities. */
export function MessageList({
  channelId,
  className,
  nameFor,
  avatarFor,
  resolveMention,
  onRetry,
  onMentionClick,
  renderMessage,
  renderEmpty,
  renderLoadMore,
}: MessageListProps): ReactNode {
  const chat = useChatom();
  const t = useT();
  const { messages, loading, hasMore, loadMore } = useMessages(channelId);
  const MessageComponent = resolveComponent<MessageItemProps>(useComponents(), "Message", DefaultMessageItem);

  const me = chat.effectiveActor;
  const items: ReactNode[] = [];
  let prevDay = "";
  let prevSender: string | null = null;
  for (let i = messages.length - 1; i >= 0; i -= 1) {
    const message = messages[i];
    if (!message) continue;
    const day = dayKey(message.created_at);
    if (day && day !== prevDay && message.created_at) {
      items.push(
        <div key={`divider-${day}`} className="chatom-date-divider">
          {formatDayValue(message.created_at, day, t)}
        </div>,
      );
      prevSender = null;
    }
    prevDay = day;
    const senderKey = `${message.sender.type}:${message.sender.id}`;
    const own = me?.type === message.sender.type && me.id === message.sender.id;
    const grouped = senderKey === prevSender;
    prevSender = senderKey;
    items.push(
      renderMessage ? (
        <div key={message.id}>
          {renderMessage({ message, own, grouped, retry: (id) => onRetry?.(id) })}
        </div>
      ) : (
        <MessageComponent
          key={message.id}
          message={message}
          own={own}
          grouped={grouped}
          authorName={nameFor?.(message.sender.id, message.sender)}
          authorAvatar={avatarFor?.(message.sender.id, message.sender) ?? null}
          resolveMention={resolveMention}
          onRetry={onRetry}
          onMentionClick={onMentionClick}
        />
      ),
    );
  }

  const scroller = useRef<HTMLDivElement | null>(null);
  const scrollAnchor = useRef<{ newest: string | undefined; height: number; top: number } | null>(null);
  const newestId = messages[0]?.id;
  useLayoutEffect(() => {
    const el = scroller.current;
    if (!el) return;
    const previous = scrollAnchor.current;
    const nearBottom = previous === null || previous.height - previous.top - el.clientHeight < 80;
    if (previous === null || (newestId !== previous.newest && nearBottom)) {
      el.scrollTop = el.scrollHeight;
    } else if (newestId === previous.newest) {
      el.scrollTop = previous.top + el.scrollHeight - previous.height;
    }
    scrollAnchor.current = { newest: newestId, height: el.scrollHeight, top: el.scrollTop };
  }, [messages.length, newestId]);

  return (
    <div
      ref={scroller}
      className={cx("chatom-message-list", className)}
      data-testid="message-list"
      onScroll={(event) => {
        const el = event.currentTarget;
        scrollAnchor.current = { newest: newestId, height: el.scrollHeight, top: el.scrollTop };
      }}
    >
      {hasMore && (
        <div className="chatom-message-list__load-more">
          {renderLoadMore ? renderLoadMore({ loadMore, loading }) : (
            <button type="button" disabled={loading} onClick={() => void loadMore()}>
              {t("loadOlder", "Load older messages")}
            </button>
          )}
        </div>
      )}

      {!loading && messages.length === 0 && (renderEmpty ? renderEmpty() : (
        <div className="chatom-message-list__empty">{t("noMessages", "No messages yet.")}</div>
      ))}

      {items}
    </div>
  );
}
/* eslint-enable react-hooks/static-components */
