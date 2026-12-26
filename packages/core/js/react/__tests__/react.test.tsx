import { eventEnvelope } from "../../core/__tests__/eventEnvelope.js";
import { afterEach, describe, expect, it } from "vitest";
import {
  act,
  cleanup,
  fireEvent,
  render,
  renderHook,
  screen,
  waitFor,
} from "@testing-library/react";
import type { ReactNode } from "react";
import {
  channelName,
  type ChatomChat,
  type FetchLike,
} from "@axiomasoft/chatom";
import {
  channelPage,
  channelRecord,
  flush,
  makeChat,
  makeFetch,
  recovery,
  serverMessage,
} from "./helpers.js";
import { ChatomProvider, useChatom } from "../context.js";
import { useChannel } from "../hooks/useChannel.js";
import { useChannels } from "../hooks/useChannels.js";
import { useReadReceipts } from "../hooks/useReadReceipts.js";
import { useSendMessage } from "../hooks/useSendMessage.js";
import { useSignal } from "../useSignal.js";
import { MessageItem } from "../components/MessageItem.js";
import { MessageList } from "../components/MessageList.js";
import { MessageInput } from "../components/MessageInput.js";
import { ChannelList } from "../components/ChannelList.js";
import { Avatar } from "../components/Avatar.js";
import { ChatomComponents } from "../components/registry.js";

afterEach(cleanup);

/** Wrap children under a `ChatomProvider` bound to `chat`. */
function wrap(chat: ChatomChat) {
  return function Wrapper({ children }: { children: ReactNode }) {
    return <ChatomProvider chat={chat}>{children}</ChatomProvider>;
  };
}

describe("ChatomProvider / useChatom", () => {
  it("provides the chat to descendants", () => {
    const { fetch } = makeFetch([]);
    const { chat } = makeChat(fetch);
    const { result } = renderHook(() => useChatom(), { wrapper: wrap(chat) });
    expect(result.current).toBe(chat);
  });

  it("throws a clear error without a provider", () => {
    expect(() => renderHook(() => useChatom())).toThrowError(
      /No ChatomChat provided/,
    );
  });
});

describe("MessageList", () => {
  it("renders store messages and shows a new message on a realtime event", async () => {
    const { fetch } = makeFetch([
      { json: recovery([serverMessage({ id: "m1", body: "first" })]) },
    ]);
    const { chat, transport } = makeChat(fetch, { userId: "42" });

    render(<MessageList channelId="c" />, { wrapper: wrap(chat) });
    await flush();

    await waitFor(() => { expect(screen.getAllByTestId("message")).toHaveLength(1); },
    );
    expect(screen.getByTestId("message-list").textContent).toContain("first");

    act(() => {
      transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
        id: "m2",
        channel_id: "c",
        sender: { type: "user", id: "99" },
        type: "regular",
        body: "live-arrival",
        resource_revision: 1,
        channel_position: 2,
      }));
    });

    await waitFor(() => { expect(screen.getAllByTestId("message")).toHaveLength(2); },
    );
    expect(screen.getByTestId("message-list").textContent).toContain(
      "live-arrival",
    );
  });

  it("aligns own messages right, groups same-author runs, inserts a date divider", async () => {
    const { fetch } = makeFetch([
      {
        json: recovery([
          serverMessage({
            id: "m3",
            sender: { type: "user", id: "99" },
            body: "from them",
            created_at: "2026-07-01T09:00:00.000Z",
          }),
          serverMessage({
            id: "m2",
            sender: { type: "user", id: "42" },
            body: "mine two",
            created_at: "2026-06-30T10:01:00.000Z",
          }),
          serverMessage({
            id: "m1",
            sender: { type: "user", id: "42" },
            body: "mine one",
            created_at: "2026-06-30T10:00:00.000Z",
          }),
        ]),
      },
    ]);
    const { chat } = makeChat(fetch, { userId: "42" });

    const { container } = render(<MessageList channelId="c" />, {
      wrapper: wrap(chat),
    });
    await flush();

    await waitFor(() => { expect(container.querySelectorAll(".chatom-message")).toHaveLength(3); },
    );
    const rows = container.querySelectorAll(".chatom-message");

    // Display order is oldest-first: m1, m2 (mine), then m3 (theirs).
    expect(required(rows[0]).getAttribute("data-message-id")).toBe("m1");
    expect(required(rows[0]).classList).toContain("chatom-message--own");
    expect(required(rows[0]).classList).not.toContain("chatom-message--grouped");

    expect(required(rows[1]).getAttribute("data-message-id")).toBe("m2");
    expect(required(rows[1]).classList).toContain("chatom-message--own");
    expect(required(rows[1]).classList).toContain("chatom-message--grouped");

    expect(required(rows[2]).getAttribute("data-message-id")).toBe("m3");
    expect(required(rows[2]).classList).not.toContain("chatom-message--own");

    expect(container.querySelectorAll(".chatom-date-divider")).toHaveLength(2);
  });
});

describe("MessageInput", () => {
  it("sends optimistically — a pending message appears immediately, then reconciles", async () => {
    // The history GET resolves at once; the send POST is GATED behind a manual
    // release so the pending optimistic row is deterministically observable
    // before the 201 settles (otherwise the near-synchronous fake-fetch would
    // reconcile it away within the same flush).
    let releasePost: (() => void) | undefined;
    const postGate = new Promise<void>((resolve) => {
      releasePost = resolve;
    });
    let call = 0;
    const fetch: FetchLike = async () => {
      call += 1;
      if (call === 1) {
        // GET history → empty page.
        return new Response(JSON.stringify(recovery([])), {
          status: 200,
          headers: { "Content-Type": "application/json" },
        });
      }
      // POST send → wait for the gate, then the server message.
      await postGate;
      return new Response(
        JSON.stringify(
          serverMessage({
            id: "server-1",
            client_message_id: "cmid-1",
            body: "hello",
          }),
        ),
        { status: 201, headers: { "Content-Type": "application/json" } },
      );
    };
    const { chat } = makeChat(fetch, {
      userId: "42",
      generateId: () => "cmid-1",
    });

    const { container } = render(
      <>
        <MessageList channelId="c" />
        <MessageInput channelId="c" />
      </>,
      { wrapper: wrap(chat) },
    );
    await flush();
    expect(container.querySelectorAll(".chatom-message")).toHaveLength(0);

    const textarea = screen.getByTestId("composer-input");
    fireEvent.change(textarea, { target: { value: "hello" } });
    fireEvent.submit(required(textarea.closest("form")));

    // The optimistic placeholder is in the list synchronously, marked pending.
    await waitFor(() => { expect(container.querySelectorAll(".chatom-message")).toHaveLength(1); },
    );
    const pending = required(container.querySelector(".chatom-message"));
    expect(pending.classList).toContain("chatom-message--pending");
    expect(container.textContent).toContain("hello");

    // Release the 201; the row reconciles to server-truth (no longer pending).
    await act(async () => {
      releasePost?.();
      await flush();
    });
    await waitFor(() => {
      const row = required(container.querySelector(".chatom-message"));
      expect(row.classList).not.toContain("chatom-message--pending");
    });
    expect(container.querySelectorAll(".chatom-message")).toHaveLength(1);
  });
});

describe("ChannelList", () => {
  it("renders channels from the store and fires select on click", async () => {
    const { fetch } = makeFetch([
      {
        json: channelPage([
          channelRecord("a", "Alpha"),
          channelRecord("b", "Beta"),
        ]),
      },
    ]);
    const { chat } = makeChat(fetch);

    const selected: string[] = [];
    render(<ChannelList onSelect={(channel) => selected.push(channel.id)} />, {
      wrapper: wrap(chat),
    });
    await flush();

    await waitFor(() => { expect(screen.getAllByTestId("channel-list-item")).toHaveLength(2); },
    );
    expect(screen.getByText("Alpha")).toBeTruthy();

    fireEvent.click(required(screen.getAllByTestId("channel-list-item")[1]));
    expect(selected).toEqual(["b"]);
  });
});

describe("useChannels", () => {
  it("updates from the store after the watch load resolves", async () => {
    const { fetch } = makeFetch([
      { json: channelPage([channelRecord("a", "Alpha")]) },
    ]);
    const { chat } = makeChat(fetch);

    const { result } = renderHook(() => useChannels(), { wrapper: wrap(chat) });
    expect(result.current.channels).toHaveLength(0);

    await waitFor(() => { expect(result.current.channels).toHaveLength(1); });
    expect(required(result.current.channels[0]).name).toBe("Alpha");
    expect(result.current.loading).toBe(false);
  });
});

describe("useSignal (useSyncExternalStore)", () => {
  it("does not lose updates pushed onto the signal", async () => {
    const { fetch } = makeFetch([
      { json: channelPage([channelRecord("a", "Alpha")]) },
    ]);
    const { chat } = makeChat(fetch);

    const { result } = renderHook(() => useSignal(chat.channels.signal()), {
      wrapper: wrap(chat),
    });
    expect(result.current).toHaveLength(0);

    // Push a second channel straight into the store (no fetch); the hook must
    // reflect it — proving the external-store subscription is live.
    await act(async () => {
      chat.store.upsertChannels([
        channelRecord("a", "Alpha"),
        channelRecord("b", "Beta"),
      ]);
      await flush();
    });

    expect(result.current).toHaveLength(2);
    expect(result.current.map((c) => c.id)).toEqual(["a", "b"]);
  });
});

describe("ChatomComponents (override registry)", () => {
  it("swaps the Avatar globally below the provider", async () => {
    const { fetch } = makeFetch([
      { json: channelPage([channelRecord("a", "Alpha")]) },
    ]);
    const { chat } = makeChat(fetch);

    function MyAvatar() {
      return <span data-testid="custom-avatar">X</span>;
    }

    render(
      <ChatomComponents overrides={{ Avatar: MyAvatar }}>
        <ChannelList />
      </ChatomComponents>,
      { wrapper: wrap(chat) },
    );
    await flush();

    await waitFor(() => { expect(screen.getByTestId("channel-list-item")).toBeTruthy(); },
    );
    // The default Avatar is gone; the override rendered instead.
    expect(screen.getByTestId("custom-avatar")).toBeTruthy();
  });

  it("falls back to the default Avatar with no override", () => {
    const { container } = render(<Avatar id="u1" name="Anna" />);
    expect(container.querySelector(".chatom-avatar")).toBeTruthy();
    expect(container.textContent).toBe("A");
  });
});

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}


describe("agent message identity", () => {
  it("uses the wire sender kind ahead of the acting event origin", () => {
    const { chat } = makeChat(makeFetch([]).fetch);
    const message = { ...serverMessage({ id: "human-message", sender: { type: "agent", id: "human-alias" } }), sender_kind: "human" as const, chatomorigin: "agent" as const };
    const view = render(<MessageItem message={message} />, { wrapper: wrap(chat) });
    expect(view.container.querySelector('[data-actor-kind="human"]')).not.toBeNull();
    expect(view.container.querySelector('[aria-label="Agent"]')).toBeNull();
  });
  it.each(["kind", "origin"])("marks and badges agent by %s", (source) => {
    const { chat } = makeChat(makeFetch([]).fetch);
    const message = { ...serverMessage({ id: "agent", sender: { type: "bot", id: "assistant" } }), ...(source === "origin" ? { chatomorigin: "agent" as const } : { sender_kind: "agent" as const }) };
    const view = render(<MessageItem message={message} />, { wrapper: wrap(chat) });
    expect(view.container.querySelector('[data-actor-kind="agent"]')).not.toBeNull();
    expect(screen.getByLabelText("Agent").textContent).toBe("Agent");
  });
});

describe("useSendMessage concurrency", () => {
  it("keeps sending true until all concurrent sends settle", async () => {
    let releaseFirst: (() => void) | undefined;
    let releaseSecond: (() => void) | undefined;
    const firstGate = new Promise<void>((resolve) => { releaseFirst = resolve; });
    const secondGate = new Promise<void>((resolve) => { releaseSecond = resolve; });
    let call = 0;
    const fetch: FetchLike = async () => {
      call += 1;
      const current = call;
      await (current === 1 ? firstGate : secondGate);
      return new Response(
        JSON.stringify(serverMessage({ id: `srv-${String(current)}`, body: `msg-${String(current)}` })),
        { status: 201, headers: { "Content-Type": "application/json" } },
      );
    };
    const { chat } = makeChat(fetch, { userId: "42" });
    const { result } = renderHook(() => useSendMessage("c"), { wrapper: wrap(chat) });

    let firstPromise!: Promise<unknown>;
    let secondPromise!: Promise<unknown>;
    act(() => {
      firstPromise = result.current.send("one");
      secondPromise = result.current.send("two");
    });
    expect(result.current.sending).toBe(true);

    await act(async () => {
      releaseFirst?.();
      await firstPromise;
    });
    expect(result.current.sending).toBe(true);

    await act(async () => {
      releaseSecond?.();
      await secondPromise;
    });
    expect(result.current.sending).toBe(false);
  });
});

describe("fine-grained selector isolation", () => {
  it("causes zero re-renders in useReadReceipts and useChannel on unrelated store updates", () => {
    const { chat } = makeChat(makeFetch([]).fetch, { actor: { type: "staff", id: "42" } });
    chat.store.upsertChannel(channelRecord("c", "General"));
    chat.store.upsertChannel(channelRecord("other", "Other"));

    let receiptRenders = 0;
    let channelRenders = 0;
    let latestUnread = -1;
    let latestName: string | undefined;

    function ReadBadge() {
      receiptRenders += 1;
      const { unreadCount } = useReadReceipts("c");
      latestUnread = unreadCount;
      return <span data-testid="badge">{unreadCount}</span>;
    }

    function ChannelHeader() {
      channelRenders += 1;
      const { channel } = useChannel("c");
      latestName = channel?.name ?? undefined;
      return <span data-testid="header">{channel?.name}</span>;
    }

    render(
      <>
        <ReadBadge />
        <ChannelHeader />
      </>,
      { wrapper: wrap(chat) },
    );

    const initialReceiptRenders = receiptRenders;
    const initialChannelRenders = channelRenders;
    expect(latestUnread).toBe(0);
    expect(latestName).toBe("General");

    // Unrelated mutations: typing, presence, messages, and another channel's unread/channel record.
    act(() => {
      chat.store.setTyping("c", "u-other");
      chat.store.setPresence("c", ["u-other"]);
      chat.store.upsertMessages("other", [
        serverMessage({ id: "o1", channel_id: "other", body: "hi" }),
      ]);
      chat.store.applyMessageRead("other", { type: "staff", id: "42" }, null, 5);
      chat.store.upsertChannel(channelRecord("other", "Renamed Other"));
    });

    expect(receiptRenders).toBe(initialReceiptRenders);
    expect(channelRenders).toBe(initialChannelRenders);

    // Updating this channel's own unread count re-renders ONLY ReadBadge, not ChannelHeader.
    act(() => {
      chat.store.applyMessageRead("c", { type: "staff", id: "42" }, null, 3);
    });
    expect(receiptRenders).toBeGreaterThan(initialReceiptRenders);
    expect(latestUnread).toBe(3);
    expect(channelRenders).toBe(initialChannelRenders);

    // Updating this channel's own record re-renders ONLY ChannelHeader, not ReadBadge.
    const receiptsBeforeChannelUpdate = receiptRenders;
    act(() => {
      chat.store.upsertChannel(channelRecord("c", "General Renamed"));
    });
    expect(channelRenders).toBeGreaterThan(initialChannelRenders);
    expect(latestName).toBe("General Renamed");
    expect(receiptRenders).toBe(receiptsBeforeChannelUpdate);
  });
});

