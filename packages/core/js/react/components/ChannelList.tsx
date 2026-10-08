/**
 * `ChannelList` (U3; styled like the Vue adapter) — renders the reactive channel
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
import { useChannels } from "../hooks/useChannels.js";
import { useChatom } from "../context.js";
import { useSignal } from "../useSignal.js";
import { resolveComponent, useComponents } from "./registry.js";
import { Avatar as DefaultAvatar } from "./Avatar.js";

/** Props for {@link ChannelList}. */
export interface ChannelListProps {
  /** Id of the currently-active channel, to mark the selected row. */
  activeChannelId?: string | undefined;
  /** Called with the channel the user activated. */
  onSelect?: ((channel: Channel) => void) | undefined;
}

function nameOf(channel: Channel): string {
  return channel.name ?? channel.id;
}

/** `HH:MM` from the channel's last-activity timestamp; empty when absent. */
function timeOf(channel: Channel): string {
  const iso = channel.last_message_at;
  if (!iso) {
    return "";
  }
  const ms = Date.parse(iso);
  if (Number.isNaN(ms)) {
    return "";
  }
  return new Date(ms).toLocaleTimeString([], {
    hour: "2-digit",
    minute: "2-digit",
  });
}

export function ChannelList({
  activeChannelId,
  onSelect,
}: ChannelListProps): ReactNode {
  const { channels, loading, error } = useChannels();

  const chat = useChatom();
  const state = useSignal(chat.store.state);

  const registry = useComponents();
  const PreviewComponent = (registry.ChannelPreview as ComponentType<{
    channel: Channel;
    unread: number;
    active: boolean;
    onSelect: () => void;
  }> | undefined) ?? null;
  const AvatarComponent = resolveComponent(registry, "Avatar", DefaultAvatar);

  function unreadFor(channelId: string): number {
    const me = chat.effectiveUserId;
    if (me === undefined) {
      return 0;
    }
    return state.unreadCounts?.[channelId]?.[`user:${me}`] ?? 0;
  }

  const isEmpty = channels.length === 0;

  if (loading && isEmpty) {
    return (
      <div className="chatom-channel-list">
        <div className="chatom-channel-list__loading">Loading channels…</div>
      </div>
    );
  }
  if (error && isEmpty) {
    return (
      <div className="chatom-channel-list">
        <div className="chatom-channel-list__error">
          Failed to load channels.
        </div>
      </div>
    );
  }
  if (isEmpty) {
    return (
      <div className="chatom-channel-list">
        <div className="chatom-channel-list__empty">No channels yet.</div>
      </div>
    );
  }

  return (
    <div className="chatom-channel-list">
      <ul className="chatom-channel-list__items">
        {channels.map((channel) => {
          const unread = unreadFor(channel.id);
          const active = channel.id === activeChannelId;
          return (
            <li
              key={channel.id}
              className={
                "chatom-channel-list__item" +
                (active ? " chatom-channel-list__item--active" : "")
              }
            >
              {PreviewComponent ? (
                <PreviewComponent
                  channel={channel}
                  unread={unread}
                  active={active}
                  onSelect={() => onSelect?.(channel)}
                />
              ) : (
                <button
                  type="button"
                  className="chatom-channel-list__button"
                  data-testid="channel-list-item"
                  onClick={() => onSelect?.(channel)}
                >
                  <AvatarComponent id={channel.id} name={nameOf(channel)} />
                  <span className="chatom-channel-list__main">
                    <span className="chatom-channel-list__top">
                      <span className="chatom-channel-list__name">
                        {nameOf(channel)}
                      </span>
                      {timeOf(channel) && (
                        <time className="chatom-channel-list__time">
                          {timeOf(channel)}
                        </time>
                      )}
                    </span>
                    <span className="chatom-channel-list__preview">
                      {channel.member_count} members
                    </span>
                  </span>
                  {unread > 0 && (
                    <span
                      className="chatom-badge"
                      aria-label={`${String(unread)} unread`}
                    >
                      {unread}
                    </span>
                  )}
                </button>
              )}
            </li>
          );
        })}
      </ul>
    </div>
  );
}
