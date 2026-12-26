import { eventEnvelope } from "../../core/__tests__/eventEnvelope.js";
import { afterEach, describe, expect, it } from "vitest";
import { defineComponent, effectScope, h, nextTick, ref, type Component } from "vue";
import { mount } from "@vue/test-utils";
import type { ChatomChat, FetchLike } from "@axiomasoft/chatom";
import ChatProvider from "../components/ChatProvider.vue";
import { useTheme } from "../theme/useTheme.js";
import { useTotalUnread } from "../widget/useTotalUnread.js";
import { usePresence } from "../composables/usePresence.js";
import { useTyping } from "../composables/useTyping.js";
import { useSendMessage } from "../composables/useSendMessage.js";
import { useReadReceipts } from "../composables/useReadReceipts.js";
import { flush, makeChat, makeFetch, serverMessage } from "./helpers.js";

const disposers: (() => void)[] = [];
afterEach(() => { for (const dispose of disposers.splice(0)) dispose(); });
function mountUnderChat(chat: ChatomChat, child: Component) {
  const wrapper = mount(defineComponent({ setup: () => () => h(ChatProvider, { chat }, { default: () => h(child) }) }));
  disposers.push(() => { wrapper.unmount(); chat.disconnect(); });
  return wrapper;
}
function required<T>(value: T | undefined): T {
  if (value === undefined) throw new Error("Expected mounted composable");
  return value;
}

describe("theme lifecycle", () => {
  it("reflects direct targets, toggles both ways and clears on scope disposal", async () => {
    const target = document.createElement("div");
    const scope = effectScope();
    const theme = required(scope.run(() => useTheme({ target, initial: "dark" })));
    expect(target.getAttribute("data-chatom-theme")).toBe("dark");
    theme.toggle(); await nextTick();
    expect(target.getAttribute("data-chatom-theme")).toBe("light");
    theme.toggle(); await nextTick();
    expect(target.getAttribute("data-chatom-theme")).toBe("dark");
    theme.setTheme("light"); await nextTick();
    expect(target.getAttribute("data-chatom-theme")).toBe("light");
    scope.stop();
    expect(target.hasAttribute("data-chatom-theme")).toBe(false);
  });

  it("binds a late template target and accepts an existing target ref", async () => {
    const scope = effectScope();
    const theme = required(scope.run(() => useTheme()));
    const target = document.createElement("div");
    theme.el.value = target;
    await nextTick();
    expect(target.getAttribute("data-chatom-theme")).toBe("light");
    scope.stop();
    const targetRef = ref<HTMLElement | null>(target);
    const second = effectScope();
    const dark = required(second.run(() => useTheme({ target: targetRef, initial: "dark" })));
    expect(dark.el).toBe(targetRef);
    expect(target.getAttribute("data-chatom-theme")).toBe("dark");
    targetRef.value = null;
    await nextTick();
    dark.toggle();
    await nextTick();
    second.stop();
  });
});

describe("store composables", () => {
  it("replays online and offline notices over the initial presence snapshot", async () => {
    let resolve!: (response: Response) => void;
    const response = new Promise<Response>((done) => { resolve = done; });
    const { chat } = makeChat(() => response);
    const wrapper = mountUnderChat(chat, defineComponent({ setup() {
      const presence = usePresence("a");
      return () => h("span", [...presence.onlineUserIds.value].sort().join(","));
    } }));
    chat.channel("a").applyEvent("presence.changed", eventEnvelope("presence.changed", { actor: { type: "user", id: "new" }, online: true }));
    chat.channel("a").applyEvent("presence.changed", eventEnvelope("presence.changed", { actor: { type: "user", id: "left" }, online: false }));
    resolve(new Response(JSON.stringify({ channel_id: "a", online: [{ type: "user", id: "existing" }, { type: "user", id: "left" }] })));
    await flush();
    expect(wrapper.text()).toBe("user:existing,user:new");
  });
  it("seeds online actors and ignores a stale presence response after switching channels", async () => {
    let resolveFirst!: (response: Response) => void;
    const first = new Promise<Response>((resolve) => { resolveFirst = resolve; });
    const fetch: FetchLike = (url) => url.includes("/a/") ? first : Promise.resolve(new Response(JSON.stringify({ channel_id: "b", online: [{ type: "agent", id: "helper" }] })));
    const { chat } = makeChat(fetch);
    const id = ref("a");
    const wrapper = mountUnderChat(chat, defineComponent({ setup() {
      const presence = usePresence(id);
      return () => h("span", presence.onlineUserIds.value.join(","));
    } }));
    id.value = "b"; await nextTick(); await flush();
    expect(wrapper.text()).toBe("agent:helper");
    resolveFirst(new Response(JSON.stringify({ channel_id: "a", online: [{ type: "user", id: "old" }] })));
    await flush();
    expect(wrapper.text()).toBe("agent:helper");
    expect(chat.store.presence("a")).toEqual([]);
  });
  it("totals only the acting viewer across channels without requiring member rosters", async () => {
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "me" });
    const wrapper = mountUnderChat(chat, defineComponent({ setup() {
      const total = useTotalUnread(); return () => h("span", String(total.value));
    } }));
    expect(wrapper.text()).toBe("0");
    chat.store.applyMessageRead("a", "me", null, 2);
    chat.store.applyMessageRead("b", "me", null, 3);
    chat.store.applyMessageRead("a", "other", null, 99);
    await nextTick();
    expect(wrapper.text()).toBe("5");
    chat.store.applyMessageRead("a", "me", "m", 0);
    await nextTick();
    expect(wrapper.text()).toBe("3");
  });

  it("shows no total when the acting viewer is anonymous", async () => {
    const { chat } = makeChat(makeFetch([]).fetch);
    chat.store.applyMessageRead("a", "other", null, 99);
    const wrapper = mountUnderChat(chat, defineComponent({ setup() {
      const total = useTotalUnread(); return () => h("span", String(total.value));
    } }));
    await nextTick(); expect(wrapper.text()).toBe("0");
  });

  it("reacts to presence and typing changes and sends explicit typing commands", async () => {
    const { fetch, calls } = makeFetch([{ json: { channel_id: "a", online: [] } }, { status: 204 }, { status: 204 }]);
    const { chat } = makeChat(fetch);
    let typing: ReturnType<typeof useTyping> | undefined;
    const wrapper = mountUnderChat(chat, defineComponent({ setup() {
      const presence = usePresence("a"); typing = useTyping("a");
      return () => h("span", `${presence.onlineUserIds.value.join(",")}:${required(typing).typingUserIds.value.join(",")}`);
    } }));
    expect(wrapper.text()).toBe(":");
    chat.store.setPresence("a", ["alice"]); chat.store.setTyping("a", "alice");
    await nextTick(); expect(wrapper.text()).toBe("alice:alice");
    await required(typing).start(); await required(typing).stop();
    expect(calls.map((call) => new URL(call.url).pathname)).toEqual(["/api/v1/chatom/channels/a/online", "/api/v1/chatom/channels/a/typing/start", "/api/v1/chatom/channels/a/typing/stop"]);
    chat.store.setPresence("a", []); chat.store.clearTyping("a", "alice");
    await nextTick(); expect(wrapper.text()).toBe(":");
  });

  it("markRead updates exact unread state from the server response", async () => {
    const { fetch, calls } = makeFetch([{ json: { channel_id: "a", member: { type: "user", id: "me" }, last_read_message_id: "m", last_read_position: 1, unread_count: 0 } }]);
    const { chat } = makeChat(fetch, { userId: "me" });
    chat.store.applyMessageRead("a", "me", null, 5);
    let receipts: ReturnType<typeof useReadReceipts> | undefined;
    const wrapper = mountUnderChat(chat, defineComponent({ setup() {
      receipts = useReadReceipts("a", "me"); return () => h("span", String(required(receipts).unreadCount.value));
    } }));
    expect(wrapper.text()).toBe("5");
    await required(receipts).markRead("m"); await nextTick();
    expect(wrapper.text()).toBe("0");
    expect(calls[0]?.url).toContain("/channels/a/read");
  });
});

describe("send and retry lifecycle", () => {
  it("surfaces failed sends, retries the pending row, and handles absent retry ids", async () => {
    let resolveResponse: ((response: Response) => void) | undefined;
    const response = new Promise<Response>((resolve) => { resolveResponse = resolve; });
    const retryFetch = makeFetch([{ json: serverMessage({ id: "server", channel_id: "a", body: "hello", client_message_id: "client-1" }) }]);
    let first = true;
    const fetch: FetchLike = (url, init) => { if (first) { first = false; return response; } return retryFetch.fetch(url, init); };
    const { chat } = makeChat(fetch, { userId: "me", generateId: () => "client-1" });
    let sender: ReturnType<typeof useSendMessage> | undefined;
    mountUnderChat(chat, defineComponent({ setup() { sender = useSendMessage("a"); return () => h("span"); } }));
    const api = required(sender);
    const sending = api.send("hello");
    const rejection = expect(sending).rejects.toThrow();
    expect(api.sending.value).toBe(true);
    expect(api.error.value).toBeNull();
    const pendingId = chat.store.messages("a")[0]?.id;
    required(resolveResponse)(new Response(JSON.stringify({ message: "denied" }), { status: 500 }));
    await rejection;
    expect(api.sending.value).toBe(false);
    expect(api.error.value).toBeInstanceOf(Error);
    expect(chat.store.messages("a")[0]?._local?.status).toBe("failed");
    const retried = await api.retry(required(pendingId));
    expect(retried?.id).toBe("server");
    expect(api.error.value).toBeNull();
    expect(api.sending.value).toBe(false);
    expect(await api.retry("missing")).toBeUndefined();
    expect(api.sending.value).toBe(false);
    expect(retryFetch.calls).toHaveLength(1);
  });

  it("surfaces retry failures and clears the in-flight flag", async () => {
    const { chat } = makeChat(makeFetch([{ status: 500 }, { status: 500 }]).fetch, { userId: "me", generateId: () => "retry-me" });
    let sender: ReturnType<typeof useSendMessage> | undefined;
    mountUnderChat(chat, defineComponent({ setup() { sender = useSendMessage("a"); return () => h("span"); } }));
    const api = required(sender);
    await expect(api.send({ body: "failed" })).rejects.toThrow();
    const localId = required(chat.store.messages("a")[0]?.id);
    await expect(api.retry(localId)).rejects.toThrow();
    expect(api.error.value).toBeInstanceOf(Error);
    expect(api.sending.value).toBe(false);
  });
});

describe("typed ActorRef identity in Vue adapter", () => {
  it("recognizes staff:42 across MessageList, ChannelList, useMessageActions, useReadReceipts, useTotalUnread, and ChatomWidget", async () => {
    const [{ default: MessageList }, { default: ChannelList }, { default: MessageActions }, { default: ChatomWidget }, { useMessageActions }, { channelPage, channelRecord, recovery }] = await Promise.all([
      import("../components/MessageList.vue"),
      import("../components/ChannelList.vue"),
      import("../components/MessageActions.vue"),
      import("../widget/ChatomWidget.vue"),
      import("../composables/useMessageActions.js"),
      import("./helpers.js"),
    ]);
    const staff = { type: "staff", id: "42" };
    const humanSameId = { type: "user", id: "42" };
    const staffMsg = serverMessage({ id: "m-staff", channel_id: "c", sender: staff, body: "staff msg" });
    const humanMsg = serverMessage({ id: "m-human", channel_id: "c", sender: humanSameId, body: "human msg" });
    const { fetch, calls } = makeFetch([
      { json: recovery([humanMsg, staffMsg], null, "c") },
      { json: channelPage([channelRecord("c", "Support")]) },
      { status: 204 },
      { status: 204 },
      { json: { channel_id: "c", member: staff, last_read_message_id: "m-staff", last_read_position: 2, unread_count: 0 } },
    ]);
    const { chat } = makeChat(fetch, { actor: staff });
    chat.store.applyMessageRead("c", staff, null, 3);
    chat.store.applyMessageRead("c", humanSameId, null, 9);

    let defaultReceipts: ReturnType<typeof useReadReceipts> | undefined;
    let explicitReceipts: ReturnType<typeof useReadReceipts> | undefined;
    let staffActions: ReturnType<typeof useMessageActions> | undefined;
    let humanActions: ReturnType<typeof useMessageActions> | undefined;

    const wrapper = mountUnderChat(chat, defineComponent({
      setup() {
        defaultReceipts = useReadReceipts("c");
        explicitReceipts = useReadReceipts("c", humanSameId);
        staffActions = useMessageActions("c", "m-staff", "42", "staff");
        humanActions = useMessageActions("c", "m-human", "42", "user");
        const total = useTotalUnread();
        return () => h("div", [
          h("span", { class: "total" }, String(total.value)),
          h(ChannelList),
          h(MessageList, { channelId: "c" }),
          h(MessageActions, { message: staffMsg }),
          h(MessageActions, { message: humanMsg }),
        ]);
      },
    }));
    await flush();
    await nextTick();

    // Unread counts isolate staff:42 (3) from user:42 (9).
    expect(wrapper.find(".total").text()).toBe("3");
    expect(required(defaultReceipts).unreadCount.value).toBe(3);
    expect(required(explicitReceipts).unreadCount.value).toBe(9);
    expect(wrapper.find(".chatom-badge").text()).toBe("3");

    // Own-message styling matches staff:42 and NOT user:42.
    const rows = wrapper.findAll('[data-testid="message"]');
    const staffRow = rows.find((r) => r.attributes("data-message-id") === "m-staff");
    const humanRow = rows.find((r) => r.attributes("data-message-id") === "m-human");
    expect(staffRow?.classes()).toContain("chatom-message--own");
    expect(humanRow?.classes()).not.toContain("chatom-message--own");

    // useMessageActions + MessageActions gate edit/delete scope on staff:42 ownership.
    expect(required(staffActions).isOwn.value).toBe(true);
    expect(required(humanActions).isOwn.value).toBe(false);
    const toolbars = wrapper.findAll(".chatom-message-actions");
    expect(toolbars[0]?.find('[aria-label="Edit message"]').exists()).toBe(true);
    expect(toolbars[1]?.find('[aria-label="Edit message"]').exists()).toBe(false);
    await toolbars[0]?.find('[aria-label="Delete message"]').trigger("click");
    await toolbars[1]?.find('[aria-label="Delete message"]').trigger("click");
    await flush();
    const deleteBodies = calls
      .filter((c) => c.method === "DELETE")
      .map((c) => JSON.parse(typeof c.body === "string" ? c.body : "{}") as { scope: string });
    expect(deleteBodies.map((b) => b.scope)).toEqual(["self", "everyone"]);

    // ChatomWidget badge reflects staff:42 unread count and drops to 0 after markRead.
    const widget = mount(ChatomWidget, { props: { chat } });
    disposers.push(() => { widget.unmount(); });
    await nextTick();
    expect(widget.find(".chatom-launcher__badge").text()).toBe("3");
    await required(defaultReceipts).markRead("m-staff");
    await nextTick();
    expect(required(defaultReceipts).unreadCount.value).toBe(0);
    expect(widget.find(".chatom-launcher__badge").exists()).toBe(false);
  });
});

describe("i18n labels/formatters, TypingIndicator nameFor, and widget part landmarks", () => {
  it("applies custom labels, formatTime, and formatDay through ChatProvider and ChatomWidget", async () => {
    const [
      { default: ChannelView },
      { default: ChatomWidget },
      { default: TypingIndicator },
      { ChatomPlugin },
      { channelPage, channelRecord, recovery },
    ] = await Promise.all([
      import("../components/ChannelView.vue"),
      import("../widget/ChatomWidget.vue"),
      import("../components/TypingIndicator.vue"),
      import("../plugin.js"),
      import("./helpers.js"),
    ]);

    const msg = serverMessage({
      id: "m1",
      channel_id: "c1",
      body: "Hola",
      created_at: "2026-07-01T14:30:00.000Z",
    });
    const fetch: FetchLike = (url) => Promise.resolve(new Response(
      JSON.stringify(url.includes("/recovery") ? recovery([msg], "next-cur", "c1") : channelPage([channelRecord("c1", "Soporte")])),
      { status: 200, headers: { "Content-Type": "application/json" } },
    ));
    const { chat } = makeChat(fetch);
    chat.store.setTyping("c1", "staff:42");

    const labels = {
      loadOlder: "Cargar anteriores",
      writeMessage: "Escribe un mensaje…",
      send: "Enviar",
      typing: "escribiendo…",
      member: "miembro",
      messages: "Mensajes",
      openChat: "Abrir chat",
    };
    const formatTime = (iso: string) => `T:${iso.slice(11, 16)}`;
    const formatDay = (iso: string) => `D:${iso.slice(0, 10)}`;

    const view = mount(defineComponent({
      setup: () => () => h(ChatProvider, { chat, labels, formatTime, formatDay }, {
        default: () => h(ChannelView, {
          channelId: "c1",
          nameFor: (id: string, actor: { type: string; id: string }) => (actor.type === "staff" && id === "42" ? "Agent Maya" : undefined),
        }),
      }),
    }));
    disposers.push(() => { view.unmount(); chat.disconnect(); });
    await flush();
    await nextTick();

    expect(view.find(".chatom-message-list__load-more button").text()).toBe("Cargar anteriores");
    expect(view.find(".chatom-date-divider").text()).toBe("D:2026-07-01");
    expect(view.find(".chatom-message__time").text()).toBe("T:14:30");
    expect(view.find('[data-testid="composer-input"]').attributes("placeholder")).toBe("Escribe un mensaje…");
    expect(view.find('[data-testid="composer-send"]').text()).toBe("Enviar");
    expect(view.find(".chatom-typing").text()).toBe("Agent Maya escribiendo…");

    // Direct TypingIndicator nameFor + ChatomPlugin app-level labels
    const typing = mount(TypingIndicator, {
      props: { channelId: "c1", nameFor: (raw) => (raw === "staff:42" ? "Maya" : undefined) },
      global: { plugins: [[ChatomPlugin, { chat, labels }]] },
    });
    disposers.push(() => { typing.unmount(); });
    expect(typing.text()).toBe("Maya escribiendo…");

    // ChatomWidget exposes part landmarks and custom labels
    const widget = mount(ChatomWidget, { props: { chat, labels, defaultOpen: true } });
    disposers.push(() => { widget.unmount(); });
    await flush();
    await nextTick();
    expect(widget.find('[part="launcher"]').attributes("aria-label")).toBe("Abrir chat");
    expect(widget.find('[part="window"]').exists()).toBe(true);
    expect(widget.find('[part="header"]').exists()).toBe(true);
    expect(widget.find(".chatom-window__title").text()).toBe("Mensajes");
  });
});


