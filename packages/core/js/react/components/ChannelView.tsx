/**
 * `ChannelView` (styled like the Vue adapter) — the per-channel container.
 * Composes the header + `MessageList` + `TypingIndicator` + `MessageInput` for
 * `channelId` and wires the failed-message `retry` through `useSendMessage`.
 * Typing start is driven off the composer's `onTyping`.
 *
 * The composer, typing indicator and avatar are resolved from the override
 * registry (`MessageInput` / `TypingIndicator` / `Avatar`), so a consumer can
 * swap any of them globally without forking this container. A `renderMessage`
 * prop forwards to `MessageList` for per-row overrides.
 *
 * Reuses the SAME `chatom-channel-view*` class hooks as the Vue adapter.
 */

import { type ReactNode } from "react";
import type { ActorRef, Channel } from "@axiomasoft/chatom";
import type { MentionResolver } from "./mentions.js";
import { cx, useT } from "../context.js";
import { adaptTypingNameFor } from "../../shared/i18n.js";
import { useChannel } from "../hooks/useChannel.js";
import { useSendMessage } from "../hooks/useSendMessage.js";
import { useTyping } from "../hooks/useTyping.js";
import { resolveComponent, useComponents } from "./registry.js";
import { MessageList, type MessageRowRenderProps } from "./MessageList.js";
import { MessageInput as DefaultMessageInput } from "./MessageInput.js";
import { TypingIndicator as DefaultTypingIndicator } from "./TypingIndicator.js";
import { Avatar as DefaultAvatar } from "./Avatar.js";

/** Props for {@link ChannelView}. */
export interface ChannelViewProps {
  /** The channel to render. */
  channelId: string;
  /** Optional extra CSS class on the root element. */
  className?: string | undefined;
  /** Map an author id → display name for message rows. */
  nameFor?: ((userId: string, actor: ActorRef) => string | undefined) | undefined;
  /** Map an author id → avatar url for message rows. */
  avatarFor?: ((userId: string, actor: ActorRef) => string | null | undefined) | undefined;
  /** Handle → actor resolver for `@mention` chips in message bodies. */
  resolveMention?: MentionResolver | undefined;
  /** Override the channel header. */
  renderHeader?: ((props: { channel: Channel | undefined; title: string; memberCount: number }) => ReactNode) | undefined;
  /** Override a single message row at this call site (forwarded to MessageList). */
  renderMessage?: ((props: MessageRowRenderProps) => ReactNode) | undefined;
  /** Override the empty-messages state (forwarded to MessageList). */
  renderEmpty?: (() => ReactNode) | undefined;
  /** Override the load-more trigger (forwarded to MessageList). */
  renderLoadMore?: ((props: { loadMore: () => Promise<boolean>; loading: boolean }) => ReactNode) | undefined;
  /** Override the message composer input. */
  renderInput?: ((props: { channelId: string; onTyping: () => void; onTypingStop: () => void }) => ReactNode) | undefined;
}

/* eslint-disable react-hooks/static-components -- Registry lookup returns pre-existing component identities. */
export function ChannelView({
  channelId,
  className,
  nameFor,
  avatarFor,
  resolveMention,
  renderHeader,
  renderMessage,
  renderEmpty,
  renderLoadMore,
  renderInput,
}: ChannelViewProps): ReactNode {
  const { channel, members } = useChannel(channelId);
  const { retry } = useSendMessage(channelId);
  const { start: startTyping, stop: stopTyping } = useTyping(channelId);
  const t = useT();

  const registry = useComponents();
  const InputComponent = resolveComponent(registry, "MessageInput", DefaultMessageInput);
  const TypingComponent = resolveComponent(registry, "TypingIndicator", DefaultTypingIndicator);
  const AvatarComponent = resolveComponent(registry, "Avatar", DefaultAvatar);

  const title = channel?.name ?? channelId;
  const memberCount = channel?.member_count ?? members.length;

  const onTyping = (): void => { void startTyping().catch(() => undefined); };
  const onTypingStop = (): void => { void stopTyping().catch(() => undefined); };

  return (
    <div className={cx("chatom-channel-view", className)}>
      {renderHeader ? renderHeader({ channel, title, memberCount }) : (
        <header className="chatom-channel-view__header">
          <AvatarComponent id={channelId} name={title} />
          <span className="chatom-channel-view__header-text">
            <span className="chatom-channel-view__title">{title}</span>
            {memberCount ? (
              <span className="chatom-channel-view__subtitle">
                {memberCount} {memberCount === 1 ? t("member", "member") : t("members", "members")}
              </span>
            ) : null}
          </span>
        </header>
      )}

      <MessageList
        channelId={channelId}
        nameFor={nameFor}
        avatarFor={avatarFor}
        resolveMention={resolveMention}
        renderMessage={renderMessage}
        renderEmpty={renderEmpty}
        renderLoadMore={renderLoadMore}
        onRetry={(id) => { void retry(id); }}
      />

      <TypingComponent channelId={channelId} nameFor={adaptTypingNameFor(nameFor)} />

      {renderInput ? renderInput({ channelId, onTyping, onTypingStop }) : (
        <InputComponent key={channelId} channelId={channelId} onTyping={onTyping} onTypingStop={onTypingStop} />
      )}
    </div>
  );
}

/* eslint-enable react-hooks/static-components */
