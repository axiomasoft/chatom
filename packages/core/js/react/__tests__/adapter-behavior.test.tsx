import { afterEach, describe, expect, it } from "vitest";
import { act, cleanup, fireEvent, render, renderHook, screen, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import type { ChatomChat } from "@axiomasoft/chatom";
import { ChatomProvider } from "../context.js";
import { useChannel } from "../hooks/useChannel.js";
import { usePresence } from "../hooks/usePresence.js";
import { useReactions } from "../hooks/useReactions.js";
import { useReadReceipts } from "../hooks/useReadReceipts.js";
import { useTyping } from "../hooks/useTyping.js";
import { useSelector } from "../useSignal.js";
import { Avatar } from "../components/Avatar.js";
import { ChannelView } from "../components/ChannelView.js";
import { TypingIndicator } from "../components/TypingIndicator.js";
import { channelRecord, makeChat, makeFetch, recovery } from "./helpers.js";

afterEach(cleanup);
function wrap(chat: ChatomChat) {
  return function Wrapper({ children }: { children: ReactNode }) {
    return <ChatomProvider chat={chat}>{children}</ChatomProvider>;
  };
}

describe("reactive adapter hooks", () => {
  it("keeps channel metadata and member rosters bound to the selected channel", () => {
    const { chat } = makeChat(makeFetch([]).fetch);
    const { result, rerender } = renderHook(({ id }) => useChannel(id), {
      initialProps: { id: "a" }, wrapper: wrap(chat),
    });
    expect(result.current.channel).toBeUndefined();
    expect(result.current.members).toEqual([]);
    act(() => {
      chat.store.upsertChannels([channelRecord("a", "Alpha"), channelRecord("b", "Beta")]);
      chat.store.applyMemberAdded("a", { type: "user", id: "alice" }, "member");
      chat.store.applyMemberAdded("b", { type: "user", id: "bob" }, "member");
    });
    expect(result.current.channel?.name).toBe("Alpha");
    expect(result.current.members.map((member) => member.member.id)).toEqual(["alice"]);
    rerender({ id: "b" });
    expect(result.current.channel?.name).toBe("Beta");
    expect(result.current.members.map((member) => member.member.id)).toEqual(["bob"]);
    expect(result.current.handle.id).toBe("b");
    chat.disconnect();
  });

  it("switches presence and typing subscriptions and sends start/stop commands", async () => {
    const { fetch, calls } = makeFetch([{ status: 204 }, { status: 204 }]);
    const { chat } = makeChat(fetch);
    const { result, rerender } = renderHook(({ id }) => ({ presence: usePresence(id), typing: useTyping(id) }), {
      initialProps: { id: "a" }, wrapper: wrap(chat),
    });
    act(() => {
      chat.store.setPresence("a", ["alice"]);
      chat.store.setTyping("a", "alice");
      chat.store.setPresence("b", ["bob"]);
      chat.store.setTyping("b", "bob");
    });
    expect(result.current.presence.onlineUserIds).toEqual(["alice"]);
    expect(result.current.typing.typingUserIds).toEqual(["alice"]);
    rerender({ id: "b" });
    expect(result.current.presence.onlineUserIds).toEqual(["bob"]);
    expect(result.current.typing.typingUserIds).toEqual(["bob"]);
    await act(async () => { await result.current.typing.start(); await result.current.typing.stop(); });
    expect(calls.map((call) => [new URL(call.url).pathname, call.method])).toEqual([
      ["/api/v1/chatom/channels/b/typing/start", "POST"], ["/api/v1/chatom/channels/b/typing/stop", "POST"],
    ]);
    chat.disconnect();
  });

  it("tracks exact viewer unread counts and marks the chosen message read", async () => {
    const { fetch, calls } = makeFetch([{ json: { channel_id: "a", member: { type: "user", id: "me" }, last_read_message_id: "m9", last_read_position: 9, unread_count: 0 } }]);
    const { chat } = makeChat(fetch, { userId: "me" });
    const { result, rerender } = renderHook(({ user }) => useReadReceipts("a", user), {
      initialProps: { user: undefined as string | undefined }, wrapper: wrap(chat),
    });
    act(() => { chat.store.applyMessageRead("a", "me", null, 4); chat.store.applyMessageRead("a", "other", null, 8); });
    expect(result.current.unreadCount).toBe(0);
    rerender({ user: "me" });
    expect(result.current.unreadCount).toBe(4);
    await act(async () => { await result.current.markRead("m9"); });
    expect(result.current.unreadCount).toBe(0);
    expect(calls[0]?.method).toBe("POST");
    expect(calls[0]?.url).toContain("/channels/a/read");
    rerender({ user: "unknown" });
    expect(result.current.unreadCount).toBe(0);
    chat.disconnect();
  });

  it("projects live store values through useSelector", () => {
    const { chat } = makeChat(makeFetch([]).fetch);
    const { result } = renderHook(() => useSelector(chat.store.state, (state) => Object.keys(state.channels).length));
    expect(result.current).toBe(0);
    act(() => { chat.store.upsertChannels([channelRecord("a"), channelRecord("b")]); });
    expect(result.current).toBe(2);
    chat.disconnect();
  });
});

describe("reaction ownership", () => {
  it("adds, removes, and rolls back both failed optimistic directions", async () => {
    const { fetch, calls } = makeFetch([
      { status: 204 }, { status: 500, json: { message: "remove failed" } },
      { status: 204 }, { status: 500, json: { message: "add failed" } },
      { status: 204 }, { status: 204 },
    ]);
    const { chat } = makeChat(fetch);
    const { result } = renderHook(() => useReactions("a", "m1"), { wrapper: wrap(chat) });
    expect(result.current.hasMine("👍")).toBe(false);
    await act(async () => { await result.current.toggle("👍"); });
    expect(result.current.hasMine("👍")).toBe(true);
    await act(async () => { await expect(result.current.toggle("👍")).rejects.toThrow(); });
    expect(result.current.hasMine("👍")).toBe(true);
    await act(async () => { await result.current.toggle("👍"); });
    expect(result.current.hasMine("👍")).toBe(false);
    await act(async () => { await expect(result.current.toggle("👍")).rejects.toThrow(); });
    expect(result.current.mine.size).toBe(0);
    await act(async () => { await result.current.add("❤️"); await result.current.remove("❤️"); });
    expect(calls.map((call) => call.method)).toEqual(["POST", "DELETE", "DELETE", "POST", "POST", "DELETE"]);
    expect(calls.every((call) => call.url.includes("/messages/m1/reactions"))).toBe(true);
    chat.disconnect();
  });
});

describe("adapter components", () => {
  it("falls back from failed avatar images and tries a replacement image", () => {
    const view = render(<Avatar id="alice" name=" Alice " src="/bad.png" size="sm" />);
    const image = screen.getByRole("img");
    expect(image.getAttribute("alt")).toBe(" Alice ");
    fireEvent.error(image);
    expect(view.container.querySelector("img")).toBeNull();
    expect(view.container.textContent).toBe("A");
    expect(view.container.querySelector(".chatom-avatar--sm")).not.toBeNull();
    view.rerender(<Avatar id="alice" src="/new.png" />);
    expect(screen.getByRole("img").getAttribute("src")).toBe("/new.png");
    view.rerender(<Avatar />);
    expect(view.container.textContent).toBe("?");
    expect(view.container.querySelector(".chatom-avatar--tinted")).toBeNull();
  });

  it("shows typing users, supports custom text, and disappears when typing stops", () => {
    const { chat } = makeChat(makeFetch([]).fetch);
    const view = render(<TypingIndicator channelId="a" />, { wrapper: wrap(chat) });
    expect(view.container.textContent).toBe("");
    act(() => { chat.store.setTyping("a", "alice"); });
    expect(view.container.textContent).toBe("alice typing…");
    view.rerender(<TypingIndicator channelId="a" render={(users) => `${String(users.length)} writing`} />);
    expect(view.container.textContent).toBe("1 writing");
    act(() => { chat.store.clearTyping("a", "alice"); });
    expect(view.container.textContent).toBe("");
    chat.disconnect();
  });

  it("composes channel metadata with a composer that signals typing", async () => {
    const { fetch, calls } = makeFetch([{ json: recovery([]) }, { status: 204 }]);
    const { chat } = makeChat(fetch);
    const view = render(<ChannelView channelId="a" />, { wrapper: wrap(chat) });
    expect(view.container.querySelector(".chatom-channel-view__title")?.textContent).toBe("a");
    await waitFor(() => { expect(calls).toHaveLength(1); });
    act(() => { chat.store.upsertChannel(channelRecord("a", "Alpha")); });
    expect(view.container.querySelector(".chatom-channel-view__title")?.textContent).toBe("Alpha");
    expect(view.container.textContent).toContain("1 member");
    fireEvent.change(screen.getByTestId("composer-input"), { target: { value: "draft" } });
    await waitFor(() => { expect(calls.some((call) => call.url.endsWith("/typing/start"))).toBe(true); });
    chat.disconnect();
  });
});
