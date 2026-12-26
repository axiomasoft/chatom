import { eventEnvelope } from "../../core/__tests__/eventEnvelope.js";
import { describe, expect, it, vi } from "vitest";
import { defineComponent, h, nextTick } from "vue";
import { mount } from "@vue/test-utils";
import { channelName } from "@axiomasoft/chatom";
import {
  channelPage,
  channelRecord,
  flush,
  makeChat,
  makeFetch,
  recovery,
  serverMessage,
} from "./helpers.js";
import { useChatom } from "../composables/useChatom.js";
import Avatar from "../components/Avatar.vue";
import ChatProvider from "../components/ChatProvider.vue";
import ChannelList from "../components/ChannelList.vue";
import MessageItem from "../components/MessageItem.vue";
import MessageList from "../components/MessageList.vue";
import MessageInput from "../components/MessageInput.vue";

/** Mount `inner` under a `ChatProvider` bound to `chat`. */
function withChat(chat: unknown, inner: () => unknown) {
  return defineComponent({
    setup() {
      return () => h(ChatProvider, { chat } as never, { default: inner });
    },
  });
}

describe("MessageList", () => {
  it("renders store messages and shows a new message on a realtime event", async () => {
    const { fetch } = makeFetch([
      { json: recovery([serverMessage({ id: "m1", body: "first" })]) },
    ]);
    const { chat, transport } = makeChat(fetch, { userId: "42" });

    const wrapper = mount(
      withChat(chat, () => h(MessageList, { channelId: "c" })),
    );
    await flush();
    await nextTick();

    expect(wrapper.findAll(".chatom-message")).toHaveLength(1);
    expect(wrapper.text()).toContain("first");

    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      id: "m2",
      channel_id: "c",
      sender: { type: "user", id: "99" },
      type: "regular",
      body: "live-arrival",
      chatomrevision: 1,
      chatomposition: 2,
    }));
    await nextTick();

    expect(wrapper.findAll(".chatom-message")).toHaveLength(2);
    expect(wrapper.text()).toContain("live-arrival");
  });
});

describe("MessageList", () => {
  it("aligns own messages right, groups same-author runs, and inserts a date divider", async () => {
    // Three messages: two by me back-to-back (same day), one by someone else
    // on the next day → expect a divider before the third, own-flag on mine,
    // grouped-flag on the second consecutive own row.
    const { fetch } = makeFetch([
      {
        json: recovery([
          // newest-first (the store keeps this order; the list reverses it)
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

    const wrapper = mount(
      withChat(chat, () => h(MessageList, { channelId: "c" })),
    );
    await flush();
    await nextTick();

    const rows = wrapper.findAll(".chatom-message");
    expect(rows).toHaveLength(3);

    // Display order is oldest-first: m1, m2 (mine), then m3 (theirs).
    expect(required(rows[0]).attributes("data-message-id")).toBe("m1");
    expect(required(rows[0]).classes()).toContain("chatom-message--own");
    expect(required(rows[0]).classes()).not.toContain("chatom-message--grouped");

    // Second of my consecutive messages is grouped.
    expect(required(rows[1]).attributes("data-message-id")).toBe("m2");
    expect(required(rows[1]).classes()).toContain("chatom-message--own");
    expect(required(rows[1]).classes()).toContain("chatom-message--grouped");

    // The other person's message is not own and (new day) not grouped.
    expect(required(rows[2]).attributes("data-message-id")).toBe("m3");
    expect(required(rows[2]).classes()).not.toContain("chatom-message--own");
    expect(required(rows[2]).classes()).not.toContain("chatom-message--grouped");

    // A date divider separates the two days.
    expect(wrapper.findAll(".chatom-date-divider")).toHaveLength(2);
  });
});

describe("MessageInput", () => {
  it("sends optimistically — a pending message appears immediately", async () => {
    const { fetch } = makeFetch([
      { json: recovery([]) }, // empty snapshot for the list
      {
        status: 201,
        json: serverMessage({
          id: "server-1",
          client_message_id: "cmid-1",
          body: "hello",
        }),
      },
    ]);
    const { chat } = makeChat(fetch, {
      userId: "42",
      generateId: () => "cmid-1",
    });

    const wrapper = mount(
      withChat(chat, () => [
        h(MessageList, { channelId: "c" }),
        h(MessageInput, { channelId: "c" }),
      ]),
    );
    await flush();
    await nextTick();
    expect(wrapper.findAll(".chatom-message")).toHaveLength(0);

    const textarea = wrapper.find("textarea");
    await textarea.setValue("hello");
    await wrapper.find("form").trigger("submit");
    await nextTick();

    // The optimistic placeholder is in the list synchronously, marked pending.
    const rows = wrapper.findAll(".chatom-message");
    expect(rows).toHaveLength(1);
    expect(required(rows[0]).classes()).toContain("chatom-message--pending");
    expect(wrapper.text()).toContain("hello");

    // After the 201 settles, the row reconciles to the server id (no longer pending).
    await flush();
    await nextTick();
    const settled = wrapper.findAll(".chatom-message");
    expect(settled).toHaveLength(1);
    expect(required(settled[0]).classes()).not.toContain("chatom-message--pending");
  });
});

describe("ChannelList", () => {
  it("renders channels and emits select on click", async () => {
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
    const wrapper = mount(
      withChat(chat, () =>
        h(ChannelList, {
          onSelect: (channel: { id: string }) => selected.push(channel.id),
        }),
      ),
    );
    await flush();
    await nextTick();

    const buttons = wrapper.findAll(".chatom-channel-list__button");
    expect(buttons).toHaveLength(2);
    expect(wrapper.text()).toContain("Alpha");

    await required(buttons[1]).trigger("click");
    expect(selected).toEqual(["b"]);
  });
});

describe("ChatProvider", () => {
  it("provides the chat so descendants can useChatom", async () => {
    const { fetch } = makeFetch([{ json: channelPage([channelRecord("a")]) }]);
    const { chat } = makeChat(fetch);

    const Probe = defineComponent({
      setup() {
        // Throws if the provider did not run; reaching render proves injection.
        useChatom();
        return () => h("div", "ok");
      },
    });

    const wrapper = mount(
      defineComponent({
        setup() {
          return () =>
            h(ChatProvider, { chat } as never, { default: () => h(Probe) });
        },
      }),
    );
    await nextTick();
    expect(wrapper.text()).toBe("ok");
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
    const wrapper = mount(withChat(chat, () => h(MessageItem, { message })));
    expect(wrapper.find('[data-actor-kind="human"]').exists()).toBe(true);
    expect(wrapper.find('[aria-label="Agent"]').exists()).toBe(false);
    wrapper.unmount();
  });
  it.each(["kind", "origin"])("marks and badges agent by %s", (source) => {
    const { chat } = makeChat(makeFetch([]).fetch);
    const message = { ...serverMessage({ id: "agent", sender: { type: "bot", id: "assistant" } }), ...(source === "origin" ? { chatomorigin: "agent" as const } : { sender_kind: "agent" as const }) };
    const wrapper = mount(withChat(chat, () => h(MessageItem, { message })));
    expect(wrapper.find('[data-actor-kind="agent"]').exists()).toBe(true);
    expect(wrapper.find('[aria-label="Agent"]').text()).toBe("Agent");
    wrapper.unmount();
  });

  it("blocks unsafe avatar image URLs in Vue Avatar component", () => {
    const jsAvatar = mount(Avatar, { props: { id: "a", name: "Alice", src: "javascript:alert(1)" } });
    expect(jsAvatar.find("img").exists()).toBe(false);
    expect(jsAvatar.text()).toBe("A");
    jsAvatar.unmount();

    const mailAvatar = mount(Avatar, { props: { id: "a", name: "Alice", src: "mailto:a@example.test" } });
    expect(mailAvatar.find("img").exists()).toBe(false);
    mailAvatar.unmount();

    const safeAvatar = mount(Avatar, { props: { id: "a", name: "Alice", src: "/avatars/alice.png" } });
    expect(safeAvatar.find("img").attributes("src")).toBe("/avatars/alice.png");
    safeAvatar.unmount();
  });
});

describe("MessageList reactivity scaling", () => {
  it("registers a constant number of store listeners for 120 messages and avoids row cascades on typing/presence", async () => {
    const messages = Array.from({ length: 120 }, (_, i) =>
      serverMessage({
        id: `m-${String(i).padStart(3, "0")}`,
        body: `Message ${String(i)}`,
        created_at: new Date(Date.UTC(2026, 5, 1, 10, Math.floor(i / 60), i % 60)).toISOString(),
        reaction_summary: i % 5 === 0 ? { "👍": 1 } : {},
        viewer_state: i % 10 === 0 ? { own_reactions: ["👍"] } : null,
      }),
    );
    const snapshot = recovery(messages);
    snapshot.pins = [{ id: "pin-1", message_id: "m-050" }];
    const { fetch } = makeFetch([{ json: snapshot }]);
    const { chat } = makeChat(fetch, { userId: "42" });

    const storeSubscribe = vi.spyOn(chat.store, "subscribe");
    const stateSubscribe = vi.spyOn(chat.store.state, "subscribe");
    const formatTime = vi.fn((iso: string) => iso.slice(11, 16));

    const wrapper = mount(
      defineComponent({
        setup() {
          return () =>
            h(
              ChatProvider,
              { chat, formatTime } as never,
              { default: () => h(MessageList, { channelId: "c" }) },
            );
        },
      }),
    );
    await flush();
    await nextTick();

    expect(wrapper.findAll('[data-testid="message"]')).toHaveLength(120);
    // Zero per-row store.subscribe() listeners (MessageReactions/MessageActions read props + injected pins).
    expect(storeSubscribe).toHaveBeenCalledTimes(0);
    // Constant number of store.state subscriptions (messages, cursor, loading, hoisted pins) — not O(N).
    expect(stateSubscribe.mock.calls.length).toBeLessThanOrEqual(6);

    // Hoisted pin Set marks m-050 as pinned and others as unpinned.
    const pinnedRow = wrapper.find('[data-message-id="m-050"]');
    expect(pinnedRow.find('[aria-label="Unpin message"]').exists()).toBe(true);
    const unpinnedRow = wrapper.find('[data-message-id="m-051"]');
    expect(unpinnedRow.find('[aria-label="Pin message"]').exists()).toBe(true);

    // Unrelated typing, presence, and other-channel mutations must not re-run row formatting.
    const callsAfterMount = formatTime.mock.calls.length;
    expect(callsAfterMount).toBe(120);
    chat.store.setTyping("c", "u-other");
    chat.store.setPresence("c", ["u-other"]);
    chat.store.upsertMessages("other-channel", [
      serverMessage({ id: "other-1", channel_id: "other-channel", body: "unrelated" }),
    ]);
    await nextTick();
    expect(formatTime).toHaveBeenCalledTimes(callsAfterMount);

    wrapper.unmount();
    chat.disconnect();
  });
});

