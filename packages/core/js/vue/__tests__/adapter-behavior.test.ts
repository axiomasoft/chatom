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
