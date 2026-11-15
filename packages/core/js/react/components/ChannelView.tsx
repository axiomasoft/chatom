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

import { useMemo, type ReactNode } from "react";
import type { ActorRef } from "@axiomasoft/chatom";
import type { MentionResolver } from "./mentions.js";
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
  /** Map an author id → display name for message rows. */
  nameFor?: ((userId: string, actor: ActorRef) => string | undefined) | undefined;
  /** Map an author id → avatar url for message rows. */
  avatarFor?: ((userId: string, actor: ActorRef) => string | null | undefined) | undefined;
  /** Handle → actor resolver for `@mention` chips in message bodies. */
  resolveMention?: MentionResolver | undefined;
  /** Override a single message row at this call site (forwarded to MessageList). */
  renderMessage?: ((props: MessageRowRenderProps) => ReactNode) | undefined;
}

/* eslint-disable react-hooks/static-components -- Registry lookup returns pre-existing component identities. */
export function ChannelView({
  channelId,
  nameFor,
  avatarFor,
  resolveMention,
  renderMessage,
}: ChannelViewProps): ReactNode {
  const { channel, members } = useChannel(channelId);
  const { retry } = useSendMessage(channelId);
  const { start: startTyping, stop: stopTyping } = useTyping(channelId);

  const registry = useComponents();
  const InputComponent = useMemo(() => resolveComponent(registry, "MessageInput", DefaultMessageInput), [registry]);
  const TypingComponent = useMemo(() => resolveComponent(registry, "TypingIndicator", DefaultTypingIndicator), [registry]);
  const AvatarComponent = useMemo(() => resolveComponent(registry, "Avatar", DefaultAvatar), [registry]);

  const title = channel?.name ?? channelId;
  const memberCount = channel?.member_count ?? members.length;

  const onRetry = (localId: string): void => {
    void retry(localId);
  };
  const onTyping = (): void => {
    void startTyping().catch(() => { /* Typing is best effort. */ });
  };
  const onTypingStop = (): void => {
    void stopTyping().catch(() => { /* The server TTL also clears typing. */ });
  };

  return (
    <div className="chatom-channel-view">
      <header className="chatom-channel-view__header">

        <AvatarComponent id={channelId} name={title} />
        <span className="chatom-channel-view__header-text">
          <span className="chatom-channel-view__title">{title}</span>
          {memberCount ? (
            <span className="chatom-channel-view__subtitle">
              {memberCount} {memberCount === 1 ? "member" : "members"}
            </span>
          ) : null}
        </span>
      </header>

      <MessageList
        channelId={channelId}
        nameFor={nameFor}
        avatarFor={avatarFor}
        resolveMention={resolveMention}
        renderMessage={renderMessage}
        onRetry={onRetry}
      />

      { }

      <TypingComponent channelId={channelId} />

      { }

      <InputComponent key={channelId} channelId={channelId} onTyping={onTyping} onTypingStop={onTypingStop} />
    </div>
  );
}

/* eslint-enable react-hooks/static-components */
