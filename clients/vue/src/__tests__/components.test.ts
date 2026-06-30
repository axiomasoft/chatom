import { describe, expect, it } from "vitest";
import { defineComponent, h, nextTick } from "vue";
import { mount } from "@vue/test-utils";
import { channelName } from "@chatom/client";
import {
  channelPage,
  channelRecord,
  flush,
  makeChat,
  makeFetch,
  page,
  serverMessage,
} from "./helpers.js";
import { useChatom } from "../composables/useChatom.js";
import ChatProvider from "../components/ChatProvider.vue";
import ChannelList from "../components/ChannelList.vue";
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
      { json: page([serverMessage({ id: "m1", body: "first" })]) },
    ]);
    const { chat, transport } = makeChat(fetch, { userId: "42" });

    const wrapper = mount(withChat(chat, () => h(MessageList, { channelId: "c" })));
    await flush();
    await nextTick();

    expect(wrapper.findAll(".chatom-message")).toHaveLength(1);
    expect(wrapper.text()).toContain("first");

    transport.emit(channelName("c"), "message.created", {
      id: "m2",
      channel_id: "c",
      sender_id: "99",
      type: "regular",
      body: "live-arrival",
    });
    await nextTick();

    expect(wrapper.findAll(".chatom-message")).toHaveLength(2);
    expect(wrapper.text()).toContain("live-arrival");
  });
});

describe("MessageInput", () => {
  it("sends optimistically — a pending message appears immediately", async () => {
    const { fetch } = makeFetch([
      { json: page([]) }, // empty history for the list
      { status: 201, json: serverMessage({ id: "server-1", client_message_id: "cmid-1", body: "hello" }) },
    ]);
    const { chat } = makeChat(fetch, { userId: "42", generateId: () => "cmid-1" });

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
    expect(rows[0]!.classes()).toContain("chatom-message--pending");
    expect(wrapper.text()).toContain("hello");

    // After the 201 settles, the row reconciles to the server id (no longer pending).
    await flush();
    await nextTick();
    const settled = wrapper.findAll(".chatom-message");
    expect(settled).toHaveLength(1);
    expect(settled[0]!.classes()).not.toContain("chatom-message--pending");
  });
});

describe("ChannelList", () => {
  it("renders channels and emits select on click", async () => {
    const { fetch } = makeFetch([
      { json: channelPage([channelRecord("a", "Alpha"), channelRecord("b", "Beta")]) },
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

    await buttons[1]!.trigger("click");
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
          return () => h(ChatProvider, { chat } as never, { default: () => h(Probe) });
        },
      }),
    );
    await nextTick();
    expect(wrapper.text()).toBe("ok");
  });
});
