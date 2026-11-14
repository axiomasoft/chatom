import { afterEach, describe, expect, it, vi } from "vitest";
import { defineComponent, h, nextTick, ref } from "vue";
import { mount } from "@vue/test-utils";
import type { ActorRef, Channel, ChatomChat } from "@axiomasoft/chatom";
import ChatProvider from "../components/ChatProvider.vue";
import MessageActions from "../components/MessageActions.vue";
import MessageInput from "../components/MessageInput.vue";
import ChannelList from "../components/ChannelList.vue";
import ChannelView from "../components/ChannelView.vue";
import MessageItem from "../components/MessageItem.vue";
import MessageList from "../components/MessageList.vue";
import { provideComponents } from "../components/registry.js";
import { ChatomPlugin } from "../plugin.js";
import { useChatom } from "../composables/useChatom.js";
import { useReactions } from "../composables/useReactions.js";
import { channelPage, channelRecord, flush, makeChat, makeFetch, recovery, serverMessage } from "./helpers.js";

const disposers: (() => void)[] = [];
afterEach(() => { for (const dispose of disposers.splice(0)) dispose(); vi.restoreAllMocks(); });
function underChat(chat: ChatomChat, child: () => ReturnType<typeof h>) {
  const wrapper = mount(defineComponent({ setup: () => () => h(ChatProvider, { chat }, { default: () => h("div", [child()]) }) }));
  disposers.push(() => { wrapper.unmount(); chat.disconnect(); });
  return wrapper;
}

describe("message action interaction", () => {
  it("removes a seeded reaction on the first click and resets ownership for another message", async () => {
    const { fetch, calls } = makeFetch([{ status: 204 }]);
    const { chat } = makeChat(fetch);
    chat.store.upsertMessages("c", [
      serverMessage({ id: "first", viewer_state: { own_reactions: ["👍"] } }),
      serverMessage({ id: "next", viewer_state: { own_reactions: ["❤️"] } }),
    ]);
    const id = ref("first");
    const Child = defineComponent({ setup() {
      const reactions = useReactions("c", id);
      return () => h("button", { onClick: () => { void reactions.toggle("👍"); } }, [...reactions.mine].join(","));
    } });
    const wrapper = underChat(chat, () => h(Child));
    expect(wrapper.text()).toBe("👍");
    await wrapper.find("button").trigger("click"); await flush();
    expect(calls[0]?.method).toBe("DELETE");
    id.value = "next"; await nextTick();
    expect(wrapper.text()).toBe("❤️");
  });

  it("unpins a message already present in the recovery snapshot", async () => {
    const { fetch, calls } = makeFetch([{ status: 204 }]);
    const { chat } = makeChat(fetch);
    const snapshot = recovery([serverMessage({ id: "m" })]);
    snapshot.pins = [{ id: "pin", message_id: "m" }];
    chat.store.replaceRecoverySnapshot("c", snapshot);
    const wrapper = underChat(chat, () => h(MessageActions, { message: serverMessage({ id: "m" }) }));
    await wrapper.find('[aria-label="Unpin message"]').trigger("click"); await flush();
    expect(calls[0]?.method).toBe("DELETE");
  });
  it("selects and removes a reaction, emits reply, and closes the picker on Escape", async () => {
    const { fetch, calls } = makeFetch([{ status: 204 }, { status: 204 }]);
    const { chat } = makeChat(fetch, { userId: "me" });
    const wrapper = underChat(chat, () => h(MessageActions, { message: serverMessage({ id: "m", sender: { type: "user", id: "me" } }), allowReply: true }));
    const actions = wrapper.findComponent(MessageActions);
    await actions.find('[aria-label="Reply"]').trigger("click");
    expect(actions.emitted("reply")).toEqual([[]]);
    await actions.find('[aria-label="Add reaction"]').trigger("click");
    const picker = actions.find('[role="menu"]');
    expect(picker.exists()).toBe(true);
    await picker.find("button").trigger("click");
    await flush();
    expect(actions.find('[role="menu"]').exists()).toBe(false);
    await actions.find('[aria-label="Add reaction"]').trigger("click");
    await actions.find('[role="menu"]').find("button").trigger("click");
    await flush();
    expect(calls.map((call) => call.method)).toEqual(["POST", "DELETE"]);
    await actions.find('[aria-label="Add reaction"]').trigger("click");
    await actions.find(".chatom-message-actions__picker").trigger("keydown", { key: "Escape" });
    expect(actions.find('[role="menu"]').exists()).toBe(false);
  });

  it("pins and unpins, and restores the pin button after a server rejection", async () => {
    const { fetch, calls } = makeFetch([{ status: 204 }, { status: 204 }, { status: 403 }]);
    const { chat } = makeChat(fetch);
    const wrapper = underChat(chat, () => h(MessageActions, { message: serverMessage({ id: "m" }) }));
    const actions = wrapper.findComponent(MessageActions);
    await actions.find('[aria-label="Pin message"]').trigger("click"); await flush();
    expect(actions.find('[aria-label="Unpin message"]').exists()).toBe(true);
    await actions.find('[aria-label="Unpin message"]').trigger("click"); await flush();
    expect(actions.find('[aria-label="Pin message"]').exists()).toBe(true);
    await actions.find('[aria-label="Pin message"]').trigger("click"); await flush();
    expect(actions.find('[aria-label="Pin message"]').exists()).toBe(true);
    expect(actions.emitted("error")?.[0]?.[0]).toBeInstanceOf(Error);
    expect(calls.map((call) => call.method)).toEqual(["POST", "DELETE", "POST"]);
    expect(calls.every((call) => call.url.includes("/messages/m/pin"))).toBe(true);
  });

  it("surfaces rejected reactions and supports a picker override close event", async () => {
    const { chat } = makeChat(makeFetch([{ status: 403 }]).fetch);
    const Picker = defineComponent({ emits: ["pick", "close"], setup(_, { emit }) { return () => h("div", [h("button", { class: "pick", onClick: () => { emit("pick", "👍"); } }, "React"), h("button", { class: "close", onClick: () => { emit("close"); } }, "Close")]); } });
    const Override = defineComponent({ setup() { provideComponents({ ReactionPicker: Picker }); return () => h(MessageActions, { message: serverMessage({ id: "m" }) }); } });
    const wrapper = underChat(chat, () => h(Override));
    const actions = wrapper.findComponent(MessageActions);
    await actions.find('[aria-label="Add reaction"]').trigger("click");
    await actions.find(".close").trigger("click");
    expect(actions.find(".close").exists()).toBe(false);
    await actions.find('[aria-label="Add reaction"]').trigger("click");
    await actions.find(".pick").trigger("click"); await flush();
    expect(actions.emitted("error")?.[0]?.[0]).toBeInstanceOf(Error);
  });
});

describe("composer keyboard interaction", () => {
  it("refreshes typing during continuous input and stops after clearing the draft", async () => {
    vi.useFakeTimers();
    try {
      const { chat } = makeChat(makeFetch([]).fetch, { userId: "me" });
      const wrapper = underChat(chat, () => h(MessageInput, { channelId: "c" }));
      const input = wrapper.findComponent(MessageInput);
      const textarea = input.find("textarea");
      await textarea.setValue("x");
      for (let count = 0; count < 8; count += 1) {
        vi.advanceTimersByTime(1000);
        await textarea.setValue(`x${String(count)}`);
      }
      expect(input.emitted("typing")).toHaveLength(3);
      await textarea.setValue("");
      expect(input.emitted("typing-stop")).toHaveLength(1);
      vi.advanceTimersByTime(8000);
      expect(input.emitted("typing")).toHaveLength(3);
    } finally {
      vi.useRealTimers();
    }
  });
  it("preserves Shift+Enter drafts and sends on Enter", async () => {
    const { fetch, calls } = makeFetch([{ json: serverMessage({ id: "sent", body: "hello" }) }]);
    const { chat } = makeChat(fetch, { userId: "me" });
    const wrapper = underChat(chat, () => h(MessageInput, { channelId: "c" }));
    const input = wrapper.findComponent(MessageInput);
    const textarea = input.find("textarea");
    await textarea.setValue("hello");
    await textarea.trigger("keydown", { key: "Enter", shiftKey: true });
    expect(calls).toHaveLength(0);
    expect(textarea.element.value).toBe("hello");
    await textarea.trigger("keydown", { key: "Enter" }); await flush();
    expect(calls).toHaveLength(1);
    expect(input.emitted("sent")).toEqual([[]]);
    expect(textarea.element.value).toBe("");
  });
});

describe("provider and channel composition", () => {
  it("passes actor identity to author resolvers without changing their first argument", async () => {
    const messages = [
      serverMessage({ id: "person", sender: { type: "user", id: "42" } }),
      serverMessage({ id: "bot", sender: { type: "agent", id: "42" } }),
    ];
    const { chat } = makeChat(makeFetch([{ json: recovery(messages) }]).fetch);
    const wrapper = underChat(chat, () => h(MessageList, { channelId: "c", nameFor: (id: string, actor: ActorRef) => `${actor.type}:${id}` }));
    await flush();
    expect(wrapper.text()).toContain("user:42");
    expect(wrapper.text()).toContain("agent:42");
  });
  it("installs ChatomPlugin at the app boundary", () => {
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "me" });
    const Child = defineComponent({ setup() { const provided = useChatom(); return () => h("span", provided.effectiveUserId); } });
    const wrapper = mount(Child, { global: { plugins: [[ChatomPlugin, { chat }]] } });
    expect(wrapper.text()).toBe("me");
    wrapper.unmount(); chat.disconnect();
  });

  it("composes nested static overrides and forwards ChannelPreview selection", async () => {
    const { chat } = makeChat(makeFetch([{ json: channelPage([channelRecord("c", "Support")]) }]).fetch);
    const Preview = defineComponent({ props: ["channel"], emits: ["select"], setup(_, { emit }) { return () => h("button", { class: "preview", onClick: () => { emit("select"); } }, "Pick"); } });
    const selections: string[] = [];
    const Inner = defineComponent({ setup() { provideComponents({ ChannelPreview: Preview }); return () => h(ChannelList, { onSelect: (channel: Channel) => { selections.push(channel.id); } }); } });
    const Outer = defineComponent({ setup() { provideComponents({ Avatar: defineComponent({ setup: () => () => h("span", "Inherited") }) }); return () => h(Inner); } });
    const wrapper = underChat(chat, () => h(Outer));
    await flush(); await nextTick();
    await wrapper.find(".preview").trigger("click");
    expect(selections).toEqual(["c"]);
  });

  it("forwards failed-message retry and draft typing through ChannelView", async () => {
    const { fetch, calls } = makeFetch([{ json: recovery([]) }, { status: 500 }, { json: serverMessage({ id: "sent", client_message_id: "local", body: "hello" }) }, { status: 204 }]);
    const { chat } = makeChat(fetch, { userId: "me", generateId: () => "local" });
    const wrapper = underChat(chat, () => h(ChannelView, { channelId: "c" }));
    await flush(); await nextTick();
    await expect(chat.channel("c").send("hello").result).rejects.toThrow();
    await nextTick();
    await wrapper.find('.chatom-message__retry').trigger("click"); await flush();
    expect(wrapper.find(".chatom-message--failed").exists()).toBe(false);
    expect(wrapper.text()).toContain("hello");
    await wrapper.find("textarea").setValue("draft"); await flush();
    expect(calls.some((call) => call.url.endsWith("/typing/start"))).toBe(true);
  });

  it("cancels edit drafts on Escape without writing, and forwards reply and mention clicks", async () => {
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "me" });
    const wrapper = underChat(chat, () => h(MessageItem, { message: serverMessage({ id: "m", sender: { type: "user", id: "me" }, body: "hello @alice" }), allowReply: true, resolveMention: { actorFor: () => ({ type: "user", id: "alice" }) } }));
    const item = wrapper.findComponent(MessageItem);
    await item.find('[aria-label="Edit message"]').trigger("click");
    await item.find("textarea").setValue("changed");
    await item.find("textarea").trigger("keydown", { key: "Escape" });
    expect(item.find("textarea").exists()).toBe(false);
    expect(item.text()).toContain("hello @alice");
    await item.find('[aria-label="Reply"]').trigger("click");
    expect(item.emitted("reply")).toHaveLength(1);
    await item.find(".chatom-mention--link").trigger("click");
    expect(item.emitted("mention-click")?.[0]).toEqual([{ type: "user", id: "alice" }]);
  });
});
