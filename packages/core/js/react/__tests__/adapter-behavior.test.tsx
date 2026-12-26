import { eventEnvelope } from "../../core/__tests__/eventEnvelope.js";
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, renderHook, screen, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import type { ChatomChat, FetchLike } from "@axiomasoft/chatom";
import { ChatomProvider } from "../context.js";
import { useChannels } from "../hooks/useChannels.js";
import { useChannel } from "../hooks/useChannel.js";
import { usePresence } from "../hooks/usePresence.js";
import { useReactions } from "../hooks/useReactions.js";
import { useReadReceipts } from "../hooks/useReadReceipts.js";
import { useTyping } from "../hooks/useTyping.js";
import { useSelector } from "../useSignal.js";
import { Avatar } from "../components/Avatar.js";
import { ChannelView } from "../components/ChannelView.js";
import { MessageInput } from "../components/MessageInput.js";
import { MessageList } from "../components/MessageList.js";
import { TypingIndicator } from "../components/TypingIndicator.js";
import { channelRecord, makeChat, makeFetch, recovery, serverMessage } from "./helpers.js";

afterEach(cleanup);
function wrap(chat: ChatomChat) {
  return function Wrapper({ children }: { children: ReactNode }) {
    return <ChatomProvider chat={chat}>{children}</ChatomProvider>;
  };
}

describe("reactive adapter hooks", () => {
  it("keeps a channel reload pending when the initial request fails late", async () => {
    let fail!: (error: Error) => void;
    let finish!: (response: Response) => void;
    const initial = new Promise<Response>((_, reject) => { fail = reject; });
    const next = new Promise<Response>((resolve) => { finish = resolve; });
    const fetch = vi.fn<FetchLike>().mockReturnValueOnce(initial).mockReturnValueOnce(next);
    const { chat } = makeChat(fetch);
    const { result } = renderHook(() => useChannels(), { wrapper: wrap(chat) });
    await waitFor(() => { expect(fetch).toHaveBeenCalledOnce(); });
    let pending!: Promise<void>;
    await act(async () => {
      pending = result.current.reload();
      fail(new Error("obsolete"));
      await initial.catch(() => undefined);
    });
    expect(result.current.loading).toBe(true);
    expect(result.current.error).toBeNull();
    await act(async () => {
      finish(new Response(JSON.stringify({ data: [], meta: { next_cursor: null } })));
      await pending;
    });
    expect(result.current.loading).toBe(false);
    expect(result.current.error).toBeNull();
    chat.disconnect();
  });

  it("replays online and offline notices over the initial presence snapshot", async () => {
    let resolve!: (response: Response) => void;
    const response = new Promise<Response>((done) => { resolve = done; });
    const { chat } = makeChat(() => response);
    const { result } = renderHook(() => usePresence("a"), { wrapper: wrap(chat) });
    act(() => {
      chat.channel("a").applyEvent("presence.changed", eventEnvelope("presence.changed", { actor: { type: "user", id: "new" }, online: true }));
      // The offline actor is not in the local store yet; the notice still supersedes the snapshot.
      chat.channel("a").applyEvent("presence.changed", eventEnvelope("presence.changed", { actor: { type: "user", id: "left" }, online: false }));
    });
    await act(async () => {
      resolve(new Response(JSON.stringify({ channel_id: "a", online: [{ type: "user", id: "existing" }, { type: "user", id: "left" }] })));
      await response;
    });
    expect([...result.current.onlineUserIds].sort()).toEqual(["user:existing", "user:new"]);
    chat.disconnect();
  });
  it("seeds online actors and ignores an older channel's presence response", async () => {
    let resolveFirst!: (response: Response) => void;
    const first = new Promise<Response>((resolve) => { resolveFirst = resolve; });
    const fetch: FetchLike = (url) => url.includes("/a/") ? first : Promise.resolve(new Response(JSON.stringify({ channel_id: "b", online: [{ type: "agent", id: "helper" }] })));
    const { chat } = makeChat(fetch);
    const { result, rerender } = renderHook(({ id }) => usePresence(id), { initialProps: { id: "a" }, wrapper: wrap(chat) });
    rerender({ id: "b" });
    await waitFor(() => { expect(result.current.onlineUserIds).toEqual(["agent:helper"]); });
    await act(async () => { resolveFirst(new Response(JSON.stringify({ channel_id: "a", online: [{ type: "user", id: "old" }] }))); await first; });
    expect(result.current.onlineUserIds).toEqual(["agent:helper"]);
    expect(chat.store.presence("a")).toEqual([]);
    chat.disconnect();
  });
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
    const { fetch, calls } = makeFetch([{ json: { channel_id: "a", online: [] } }, { json: { channel_id: "b", online: [] } }, { status: 204 }, { status: 204 }]);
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
      ["/api/v1/chatom/channels/a/online", "GET"], ["/api/v1/chatom/channels/b/online", "GET"],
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
  it("seeds ownership from viewer state and resets it when the selected message changes", async () => {
    const { fetch, calls } = makeFetch([{ status: 204 }]);
    const { chat } = makeChat(fetch);
    chat.store.upsertMessages("a", [
      serverMessage({ id: "m1", channel_id: "a", viewer_state: { own_reactions: ["👍"] } }),
      serverMessage({ id: "m2", channel_id: "a", viewer_state: { own_reactions: ["❤️"] } }),
    ]);
    const { result, rerender } = renderHook(({ id }) => useReactions("a", id), { initialProps: { id: "m1" }, wrapper: wrap(chat) });
    expect(result.current.hasMine("👍")).toBe(true);
    await act(async () => { await result.current.toggle("👍"); });
    expect(calls[0]?.method).toBe("DELETE");
    rerender({ id: "m2" });
    expect([...result.current.mine]).toEqual(["❤️"]);
    act(() => { chat.store.upsertMessage(serverMessage({ id: "m2", channel_id: "a", viewer_state: { own_reactions: [] } })); });
    expect(result.current.mine.size).toBe(0);
    chat.disconnect();
  });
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
  it("passes the actor type to display resolvers while retaining the id as their first argument", async () => {
    const messages = [
      serverMessage({ id: "person", sender: { type: "user", id: "42" } }),
      serverMessage({ id: "bot", sender: { type: "agent", id: "42" } }),
    ];
    const { chat } = makeChat(makeFetch([{ json: recovery(messages) }]).fetch);
    const view = render(<MessageList channelId="c" nameFor={(id, actor) => `${actor.type}:${id}`} />, { wrapper: wrap(chat) });
    await waitFor(() => {
      expect(view.container.textContent).toContain("user:42");
      expect(view.container.textContent).toContain("agent:42");
    });
    chat.disconnect();
  });
  it("refreshes typing while keystrokes continue and stops when the composer leaves", () => {
    vi.useFakeTimers();
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "me" });
    const typing = vi.fn();
    const stopped = vi.fn();
    try {
      const view = render(<MessageInput channelId="c" onTyping={typing} onTypingStop={stopped} />, { wrapper: wrap(chat) });
      const textarea = view.getByRole("textbox");
      fireEvent.change(textarea, { target: { value: "x" } });
      for (let count = 0; count < 8; count += 1) {
        act(() => { vi.advanceTimersByTime(1000); });
        fireEvent.change(textarea, { target: { value: `x${String(count)}` } });
      }
      expect(typing).toHaveBeenCalledTimes(3);
      view.unmount();
      expect(stopped).toHaveBeenCalledOnce();
      act(() => { vi.advanceTimersByTime(8000); });
      expect(typing).toHaveBeenCalledTimes(3);
    } finally {
      vi.useRealTimers();
      chat.disconnect();
    }
  });

  it("anchors older history to the reader's latest scroll position", async () => {
    const { chat } = makeChat(makeFetch([{ json: recovery([serverMessage({ id: "newest", position: 2 })]) }]).fetch);
    const view = render(<MessageList channelId="c" />, { wrapper: wrap(chat) });
    await waitFor(() => { expect(view.container.querySelectorAll('[data-testid="message"]')).toHaveLength(1); });
    const scroller = view.getByTestId("message-list");
    let height = 1000;
    Object.defineProperty(scroller, "scrollHeight", { get: () => height, configurable: true });
    Object.defineProperty(scroller, "clientHeight", { value: 200, configurable: true });
    scroller.scrollTop = 200;
    fireEvent.scroll(scroller);
    height = 1400;
    act(() => { chat.store.upsertMessages("c", [serverMessage({ id: "older", position: 1, created_at: "2026-06-29T10:00:00.000Z" })]); });
    expect(scroller.scrollTop).toBe(600);
    chat.disconnect();
  });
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

  it("blocks unsafe avatar protocols and suppresses redundant useSelector re-renders", () => {
    const view = render(<Avatar id="alice" name="Alice" src="javascript:alert(1)" />);
    expect(view.container.querySelector("img")).toBeNull();
    expect(view.container.textContent).toBe("A");
    view.rerender(<Avatar id="alice" name="Alice" src="mailto:alice@example.test" />);
    expect(view.container.querySelector("img")).toBeNull();

    const { chat } = makeChat(makeFetch([]).fetch);
    let renders = 0;
    const { result } = renderHook(() => {
      renders += 1;
      return useSelector(chat.store.state, (s) => s.channels.c1?.name ?? "");
    });
    expect(result.current).toBe("");
    const baseRenders = renders;
    act(() => {
      chat.store.setTyping("other", "u1");
    });
    expect(renders).toBe(baseRenders);
    act(() => {
      chat.store.upsertChannel(channelRecord("c1", "General"));
    });
    expect(result.current).toBe("General");
    expect(renders).toBe(baseRenders + 1);
    chat.disconnect();
  });

  it("handles typed ActorRef identity across MessageList, ChannelList, and useReadReceipts", async () => {
    const [{ ChannelList }, { channelPage }] = await Promise.all([
      import("../components/ChannelList.js"),
      import("./helpers.js"),
    ]);
    const staff = { type: "staff", id: "42" };
    const humanSameId = { type: "user", id: "42" };
    const messages = [
      serverMessage({ id: "m-staff", channel_id: "c", sender: staff, body: "staff" }),
      serverMessage({ id: "m-human", channel_id: "c", sender: humanSameId, body: "human" }),
    ];
    const fetch: FetchLike = (url) => Promise.resolve(new Response(
      JSON.stringify(url.includes("/recovery") ? recovery(messages, null, "c") : channelPage([channelRecord("c", "Support")])),
      { status: 200, headers: { "Content-Type": "application/json" } },
    ));
    const { chat } = makeChat(fetch, { actor: staff });
    chat.store.applyMessageRead("c", staff, null, 4);
    chat.store.applyMessageRead("c", humanSameId, null, 9);

    const view = render(
      <>
        <ChannelList />
        <MessageList channelId="c" />
      </>,
      { wrapper: wrap(chat) },
    );

    await waitFor(() => {
      const staffRow = view.container.querySelector('[data-message-id="m-staff"]');
      const humanRow = view.container.querySelector('[data-message-id="m-human"]');
      expect(staffRow?.className).toContain("chatom-message--own");
      expect(humanRow?.className).not.toContain("chatom-message--own");
      expect(view.container.querySelector(".chatom-badge")?.textContent).toBe("4");
    });

    const defaultHook = renderHook(() => useReadReceipts("c"), { wrapper: wrap(chat) });
    expect(defaultHook.result.current.unreadCount).toBe(4);
    const explicitHook = renderHook(() => useReadReceipts("c", humanSameId), { wrapper: wrap(chat) });
    expect(explicitHook.result.current.unreadCount).toBe(9);
    chat.disconnect();
  });

  it("supports custom labels, TypingIndicator nameFor, className forwarding, and composition render props", async () => {
    const [{ ChannelList }, { MessageItem }, { channelPage }] = await Promise.all([
      import("../components/ChannelList.js"),
      import("../components/MessageItem.js"),
      import("./helpers.js"),
    ]);
    const fetch: FetchLike = (url) => Promise.resolve(new Response(
      JSON.stringify(url.includes("/recovery") ? recovery([], "cur-2", "c1") : channelPage([])),
      { status: 200, headers: { "Content-Type": "application/json" } },
    ));
    const { chat } = makeChat(fetch);
    const { chat: emptyChat } = makeChat(fetch);
    chat.store.setTyping("c1", "staff:42");

    const view = render(
      <>
        <ChatomProvider
          chat={chat}
          labels={{
            noMessages: "Sin mensajes",
            writeMessage: "Escribir…",
            send: "Enviar",
            loadOlder: "Más antiguos",
            typing: "escribiendo…",
          }}
        >
          <ChannelView
            channelId="c1"
            className="custom-view"
            nameFor={(id, actor) => (actor.type === "staff" && id === "42" ? "Agent Maya" : undefined)}
            renderHeader={({ title }) => <div data-testid="custom-header">HDR:{title}</div>}
            renderLoadMore={({ loadMore }) => (
              <button type="button" data-testid="custom-load-more" onClick={() => void loadMore()}>
                Older
              </button>
            )}
            renderEmpty={() => <div data-testid="custom-empty">Empty view</div>}
            renderInput={({ channelId }) => <div data-testid="custom-input">IN:{channelId}</div>}
          />
          <MessageList channelId="c1" className="custom-list" />
          <MessageInput channelId="c1" className="custom-composer" />
          <MessageItem message={serverMessage({ id: "m1", channel_id: "c1" })} className="custom-item" />
          <TypingIndicator
            channelId="c1"
            className="custom-typing"
            nameFor={(raw) => (raw === "staff:42" ? "Maya" : undefined)}
          />
        </ChatomProvider>
        <ChatomProvider chat={emptyChat}>
          <ChannelList className="custom-channels" renderEmpty={() => <div data-testid="custom-ch-empty">None</div>} />
        </ChatomProvider>
      </>,
    );

    await waitFor(() => {
      expect(view.getByTestId("custom-header").textContent).toBe("HDR:c1");
      expect(view.getByTestId("custom-load-more").textContent).toBe("Older");
      expect(view.getByTestId("custom-empty").textContent).toBe("Empty view");
      expect(view.getByTestId("custom-input").textContent).toBe("IN:c1");
      expect(view.getByTestId("custom-ch-empty").textContent).toBe("None");
      expect(view.container.querySelector(".chatom-message-list.custom-list .chatom-message-list__empty")?.textContent).toBe("Sin mensajes");
    });

    expect(view.container.querySelector(".chatom-channel-view.custom-view")).not.toBeNull();
    expect(view.container.querySelector(".chatom-channel-list.custom-channels")).not.toBeNull();
    expect(view.container.querySelector(".chatom-message-input.custom-composer")).not.toBeNull();
    expect(view.container.querySelector(".chatom-message.custom-item")).not.toBeNull();
    expect(view.container.querySelector(".chatom-typing.custom-typing")?.textContent).toBe("Maya escribiendo…");
    expect(view.container.querySelector(".custom-view .chatom-typing")?.textContent).toBe("Agent Maya escribiendo…");
    expect(view.getByTestId("composer-input").getAttribute("placeholder")).toBe("Escribir…");
    expect(view.getByTestId("composer-send").textContent).toBe("Enviar");
    chat.disconnect();
    emptyChat.disconnect();
  });
});


