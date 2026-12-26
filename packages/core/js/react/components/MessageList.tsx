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

import {
  useLayoutEffect,
  useMemo,
  useRef,
  type ReactNode,
} from "react";
import type { ActorRef, StoredMessage } from "@axiomasoft/chatom";
import { dayKey } from "../../shared/time.js";
import { useMessages } from "../hooks/useMessages.js";
import { useChatom } from "../context.js";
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
}

/** A display row: either a message (with derived flags) or a date divider. */
type Row =
  | { kind: "message"; message: StoredMessage; own: boolean; grouped: boolean }
  | { kind: "divider"; key: string; label: string };

/** A friendly day label (Today / Yesterday / locale date). */
function dayLabel(iso: string, key: string): string {
  const today = new Date();
  if (key === dayKey(today.toISOString())) return "Today";
  today.setDate(today.getDate() - 1);
  if (key === dayKey(today.toISOString())) return "Yesterday";
  return new Date(Date.parse(iso)).toLocaleDateString([], {
    day: "numeric",
    month: "short",
    year: "numeric",
  });
}

export function MessageList({
  channelId,
  nameFor,
  avatarFor,
  resolveMention,
  onRetry,
  onMentionClick,
  renderMessage,
}: MessageListProps): ReactNode {
  const chat = useChatom();
  const { messages, loading, hasMore, loadMore } = useMessages(channelId);

  const registry = useComponents();
  const MessageComponent = resolveComponent<MessageItemProps>(
    registry,
    "Message",
    DefaultMessageItem,
  );

  // Store order is newest-first; display oldest-first and weave in dividers +
  // grouping/ownership flags.
  const rows = useMemo<Row[]>(() => {
    const ordered = [...messages].reverse();
    const me = chat.effectiveActor;
    const out: Row[] = [];
    let prevDay = "";
    let prevSender: string | null = null;

    for (const message of ordered) {
      const day = dayKey(message.created_at);
      if (day && day !== prevDay && message.created_at) {
        out.push({
          kind: "divider",
          key: `divider-${day}`,
          label: dayLabel(message.created_at, day),
        });
        prevSender = null;
      }
      prevDay = day;

      const senderKey = `${message.sender.type}:${message.sender.id}`;
      const own = me?.type === message.sender.type && me.id === message.sender.id;
      const grouped = senderKey === prevSender;
      prevSender = senderKey;

      out.push({ kind: "message", message, own, grouped });
    }
    return out;
  }, [messages, chat]);

  const isEmpty = messages.length === 0 && !loading;

  // Stay on the newest row only when it changes and the reader is already there.
  // Older pages are prepended, so keep the row that was on screen.
  const scroller = useRef<HTMLDivElement | null>(null);
  const scrollAnchor = useRef<{ newest: string | undefined; height: number; top: number } | null>(null);
  const newestId = messages[0]?.id;
  useLayoutEffect(() => {
    const el = scroller.current;
    if (!el) {
      return;
    }
    const previous = scrollAnchor.current;
    const nearBottom = previous === null || previous.height - previous.top - el.clientHeight < 80;
    if (previous === null || (newestId !== previous.newest && nearBottom)) {
      el.scrollTop = el.scrollHeight;
    } else if (newestId === previous.newest) {
      el.scrollTop = previous.top + el.scrollHeight - previous.height;
    }
    scrollAnchor.current = { newest: newestId, height: el.scrollHeight, top: el.scrollTop };
  }, [messages.length, newestId]);

  const retry = (localId: string): void => onRetry?.(localId);

  return (
    <div
      ref={scroller}
      className="chatom-message-list"
      data-testid="message-list"
      onScroll={(event) => {
        const el = event.currentTarget;
        scrollAnchor.current = { newest: newestId, height: el.scrollHeight, top: el.scrollTop };
      }}
    >
      {hasMore && (
        <div className="chatom-message-list__load-more">
          <button
            type="button"
            disabled={loading}
            onClick={() => void loadMore()}
          >
            Load older messages
          </button>
        </div>
      )}

      {isEmpty && (
        <div className="chatom-message-list__empty">No messages yet.</div>
      )}

      {rows.map((row) =>
        row.kind === "divider" ? (
          <div key={row.key} className="chatom-date-divider">
            {row.label}
          </div>
        ) : renderMessage ? (
          <div key={row.message.id}>
            {renderMessage({
              message: row.message,
              own: row.own,
              grouped: row.grouped,
              retry,
            })}
          </div>
        ) : (
          <MessageComponent
            key={row.message.id}
            message={row.message}
            own={row.own}
            grouped={row.grouped}
            authorName={nameFor?.(row.message.sender.id, row.message.sender)}
            authorAvatar={avatarFor?.(row.message.sender.id, row.message.sender) ?? null}
            resolveMention={resolveMention}
            onRetry={retry}
            onMentionClick={onMentionClick}
          />
        ),
      )}
    </div>
  );
}
