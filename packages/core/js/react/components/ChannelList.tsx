/**
 * `ChannelList` (styled like the Vue adapter) — renders the reactive channel
 * list from `useChannels` and calls `onSelect` when a row is activated.
 *
 * The default row carries an avatar, the channel name, the last-message time, and
 * the acting user's unread badge (read off the member roster in the store, kept
 * reactive). A consumer can swap the whole row via the `ChannelPreview` registry
 * key or the avatar alone via `Avatar`.
 *
 * Reuses the SAME `chatom-channel-list*` / `chatom-badge` class hooks as the Vue
 * adapter (styles from `@axiomasoft/chatom/vue/style.css`).
 */

import { type ComponentType, type ReactNode } from "react";
import type { Channel } from "@axiomasoft/chatom";
import { formatClockTime } from "../../shared/time.js";
import { useChannels } from "../hooks/useChannels.js";
import { cx, useChatom, useT } from "../context.js";
import { useSignal } from "../useSignal.js";
import { resolveComponent, useComponents } from "./registry.js";
import { Avatar as DefaultAvatar } from "./Avatar.js";

/** Props for {@link ChannelList}. */
export interface ChannelListProps {
  /** Id of the currently-active channel, to mark the selected row. */
  activeChannelId?: string | undefined;
  /** Optional extra CSS class on the root element. */
  className?: string | undefined;
  /** Called with the channel the user activated. */
  onSelect?: ((channel: Channel) => void) | undefined;
  /** Override the empty state when there are no channels. */
  renderEmpty?: (() => ReactNode) | undefined;
}

export function ChannelList({
  activeChannelId,
  className,
  onSelect,
  renderEmpty,
}: ChannelListProps): ReactNode {
  const { channels, loading, error } = useChannels();
  const chat = useChatom();
  const t = useT();
  const state = useSignal(chat.store.state);

  const registry = useComponents();
  const PreviewComponent = registry.ChannelPreview as ComponentType<{
    channel: Channel;
    unread: number;
    active: boolean;
    onSelect: () => void;
  }> | undefined;
  const AvatarComponent = resolveComponent(registry, "Avatar", DefaultAvatar);

  const me = chat.effectiveActor;
  const meKey = me ? `${me.type}:${me.id}` : "";
  const isEmpty = channels.length === 0;

  return (
    <div className={cx("chatom-channel-list", className)}>
      {isEmpty ? (
        loading ? (
          <div className="chatom-channel-list__loading">{t("loadingChannels", "Loading channels…")}</div>
        ) : error ? (
          <div className="chatom-channel-list__error">{t("failedChannels", "Failed to load channels.")}</div>
        ) : renderEmpty ? renderEmpty() : (
          <div className="chatom-channel-list__empty">{t("noChannels", "No channels yet.")}</div>
        )
      ) : (
        <ul className="chatom-channel-list__items">
          {channels.map((channel) => {
            const { id, member_count, last_message_at } = channel;
            const unread = meKey ? (state.unreadCounts?.[id]?.[meKey] ?? 0) : 0;
            const active = id === activeChannelId;
            const name = channel.name ?? id;
            const time = formatClockTime(last_message_at);
            const select = () => onSelect?.(channel);
            return (
              <li
                key={id}
                className={cx("chatom-channel-list__item", active && "chatom-channel-list__item--active")}
              >
                {PreviewComponent ? (
                  <PreviewComponent
                    channel={channel}
                    unread={unread}
                    active={active}
                    onSelect={select}
                  />
                ) : (
                  <button
                    type="button"
                    className="chatom-channel-list__button"
                    data-testid="channel-list-item"
                    onClick={select}
                  >
                    <AvatarComponent id={id} name={name} />
                    <span className="chatom-channel-list__main">
                      <span className="chatom-channel-list__top">
                        <span className="chatom-channel-list__name">{name}</span>
                        {time && <time className="chatom-channel-list__time">{time}</time>}
                      </span>
                      <span className="chatom-channel-list__preview">
                        {member_count} {t("members", "members")}
                      </span>
                    </span>
                    {unread > 0 && (
                      <span className="chatom-badge" aria-label={`${String(unread)} ${t("unread", "unread")}`}>
                        {unread}
                      </span>
                    )}
                  </button>
                )}
              </li>
            );
          })}
        </ul>
      )}
    </div>
  );
}
