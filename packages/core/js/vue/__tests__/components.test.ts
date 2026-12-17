import { eventEnvelope } from "../../core/__tests__/eventEnvelope.js";
import { describe, expect, it, vi } from "vitest";
import { defineComponent, h, inject, nextTick, onMounted, ref, type ComputedRef } from "vue";
import { mount } from "@vue/test-utils";
import { ChatomChat, ChatomClient, FakeTransport, channelName, type MessageAttachmentInput } from "@axiomasoft/chatom";
import {
  channelPage,
  channelRecord,
  flush,
  makeChat,
  makeFetch,
  recovery,
  serverMessage,
} from "./helpers.js";
import { provideChatom, useChatom } from "../composables/useChatom.js";
import Avatar from "../components/Avatar.vue";
import ChatProvider from "../components/ChatProvider.vue";
import ChannelList from "../components/ChannelList.vue";
import ChannelView from "../components/ChannelView.vue";
import MessageItem from "../components/MessageItem.vue";
import MessageList from "../components/MessageList.vue";
import MessageInput from "../components/MessageInput.vue";
import {
  provideExtensions, type ComposerDraft, type ComposerDraftAdapter, type ComposerDraftState, type ComposerSendAttempt,
} from "../index.js";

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

describe("ChannelView", () => {
  it("starts with empty text in each channel without a draft adapter", async () => {
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "42" });
    const channelId = ref("a");
    const wrapper = mount(withChat(chat, () => h(ChannelView, { channelId: channelId.value })));
    await wrapper.get("textarea").setValue("unsent in a");

    channelId.value = "b";
    await nextTick();
    expect(wrapper.get("textarea").element.value).toBe("");

    channelId.value = "a";
    await nextTick();
    expect(wrapper.get("textarea").element.value).toBe("");
    wrapper.unmount();
    chat.disconnect();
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

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (error: Error) => void;
  const promise = new Promise<T>((accept, fail) => { resolve = accept; reject = fail; });
  return { promise, resolve, reject };
}

function draftStore(seed: Record<string, ComposerDraft> = {}) {
  const controller = new AbortController();
  const records = new Map(Object.entries(seed));
  let revision = 0;
  const adapter = {
    signal: controller.signal,
    load: vi.fn<ComposerDraftAdapter["load"]>((channelId) => Promise.resolve(records.get(channelId) ?? null)),
    save: vi.fn<ComposerDraftAdapter["save"]>((channelId, text, expected) => {
      const current = records.get(channelId) ?? null;
      if ((current?.revision ?? null) !== expected) return Promise.resolve({ kind: "conflict", current });
      const draft = { text, revision: `revision-${String(++revision)}` };
      records.set(channelId, draft);
      return Promise.resolve({ kind: "saved", draft });
    }),
    clear: vi.fn<ComposerDraftAdapter["clear"]>((channelId, expected) => {
      const current = records.get(channelId) ?? null;
      if (current?.revision !== expected) return Promise.resolve({ kind: "conflict", current });
      records.delete(channelId);
      return Promise.resolve({ kind: "cleared" });
    }),
  };
  return { adapter, controller, records };
}

const withComposerChat = (chat: Parameters<typeof provideChatom>[0], render: () => ReturnType<typeof h>) =>
  defineComponent({
    setup() {
      provideChatom(chat);
      return () => h("div", [render()]);
    },
  });

describe("composer draft integration", () => {
  it("passes draft status and preserves the ChannelView input and typing slots", async () => {
    const { fetch, calls } = makeFetch([]);
    const { chat } = makeChat(fetch, { userId: "42" });
    const { adapter } = draftStore({ a: { text: "restored a", revision: "a0" } });
    const channelId = ref("a");
    const draftState = vi.fn();
    const wrapper = mount(withComposerChat(chat, () => h(ChannelView, {
      channelId: channelId.value, draftAdapter: adapter, onDraftState: draftState,
    }, {
      typing: ({ channelId }: { channelId: string }) => h("span", { class: "custom-typing" }, channelId),
      "draft-status": ({ state }: { state: ComposerDraftState }) => h("span", { class: "draft-status" }, state.kind),
    })));
    await flush();
    expect(wrapper.get("textarea").element.value).toBe("restored a");
    expect(wrapper.get(".draft-status").text()).toBe("idle");
    expect(draftState).toHaveBeenLastCalledWith({ kind: "idle", channelId: "a" });

    await wrapper.get("textarea").setValue("editing");
    channelId.value = "b";
    await nextTick();
    await flush();
    expect(calls.map(({ url }) => url)).toEqual(expect.arrayContaining([
      expect.stringContaining("/channels/a/typing/start"),
      expect.stringContaining("/channels/a/typing/stop"),
    ]));
    expect(calls.some(({ url }) => url.includes("/channels/b/typing/stop"))).toBe(false);
    expect(wrapper.get(".custom-typing").text()).toBe("b");

    wrapper.unmount();

    const custom = mount(withComposerChat(chat, () => h(ChannelView, {
      channelId: "b", draftAdapter: adapter,
    }, {
      input: ({ channelId, onTyping }: { channelId: string; onTyping: () => void }) => h("button", { class: "custom-input", onClick: onTyping }, channelId),
    })));
    expect(custom.find("textarea").exists()).toBe(false);
    expect(custom.get(".custom-input").text()).toBe("b");
    await custom.get(".custom-input").trigger("click");
    await flush();
    expect(calls.some(({ url }) => url.includes("/channels/b/typing/start"))).toBe(true);
    custom.unmount();
    chat.disconnect();
  });

  it("waits for preparation, captures immutable attachment data and leaves edits made during the wait", async () => {
    const preparation = deferred<undefined>();
    const response = deferred<Response>();
    const requests: string[] = [];
    const { chat } = makeChat((_url, init) => {
      if (typeof init?.body === "string") requests.push(init.body);
      return response.promise;
    }, { userId: "42", generateId: () => "send-1" });
    const { adapter, records } = draftStore();
    const beforeSend = vi.fn<(attempt: ComposerSendAttempt) => Promise<void>>(() => preparation.promise);
    const cleared = vi.fn();
    const attachment: MessageAttachmentInput = {
      type: "file", name: "one.pdf", size_bytes: 10, url: "https://cdn.test/one", meta: { ref: "one" },
    };
    const attachments = [attachment];
    const Row = defineComponent({
      emits: ["change"],
      setup(_props, { emit, slots, expose }) {
        expose({ clear: cleared });
        const stage = () => { emit("change", { uploading: false, attachments: [...attachments] }); };
        onMounted(stage);
        return () => h("div", [
          h("button", { type: "button", class: "stage", onClick: stage }, "Stage"),
          slots.default?.(),
        ]);
      },
    });
    const wrapper = mount(withComposerChat(chat, () => h(defineComponent({
      setup() {
        provideExtensions({ "chatom.attachments.input": Row });
        return () => h(MessageInput, { channelId: "a", draftAdapter: adapter, beforeSend });
      },
    }))));

    await wrapper.get("textarea").setValue("  original  ");
    await wrapper.get("form").trigger("submit");
    await flush();
    const attempt = required(beforeSend.mock.calls[0]?.[0]);
    expect(attempt.snapshot).toEqual({ channelId: "a", text: "  original  ", revision: "revision-1" });
    expect(Object.isFrozen(attempt.input)).toBe(true);
    expect(Object.isFrozen(attempt.input.attachments?.[0]?.meta)).toBe(true);
    expect(requests).toEqual([]);
    expect(chat.store.messages("a")).toEqual([]);

    attachment.name = "changed";
    attachments.push({ type: "file", size_bytes: 8, url: "https://cdn.test/two" });
    await wrapper.get(".stage").trigger("click");
    await wrapper.get("textarea").setValue("new draft");
    await wrapper.get("form").trigger("submit");
    expect(beforeSend).toHaveBeenCalledTimes(1);
    preparation.resolve(undefined);
    await flush();
    expect(requests).toHaveLength(1);
    expect(JSON.parse(required(requests[0]))).toEqual(attempt.input);
    expect(attempt.input.attachments?.[0]?.name).toBe("one.pdf");
    expect(cleared).not.toHaveBeenCalled();
    expect(chat.store.messages("a")[0]?._local?.status).toBe("pending");

    response.resolve(new Response(JSON.stringify(serverMessage({
      id: "ack", channel_id: "a", client_message_id: "send-1",
    })), { status: 201 }));
    await flush();
    expect(wrapper.get("textarea").element.value).toBe("new draft");
    expect(adapter.clear).toHaveBeenCalledWith("a", "revision-1");
    wrapper.unmount();
    await flush();
    expect(records.get("a")).toEqual({ text: "new draft", revision: "revision-2" });
    expect(adapter.save).toHaveBeenLastCalledWith("a", "new draft", null);
    chat.disconnect();
  });

  it("keeps the original form on hook rejection and aborts preparation on channel change", async () => {
    const next = deferred<undefined>();
    const { fetch, calls } = makeFetch([]);
    const { chat } = makeChat(fetch, { userId: "42" });
    const { adapter, records } = draftStore();
    const channelId = ref("a");
    const beforeSend = vi.fn<(attempt: ComposerSendAttempt) => Promise<void>>()
      .mockRejectedValueOnce(new Error("journal failed")).mockReturnValueOnce(next.promise);
    const cleared = vi.fn();
    const Row = defineComponent({
      emits: ["change"],
      setup(_props, { emit, slots, expose }) {
        expose({ clear: cleared });
        onMounted(() => {
          emit("change", {
            uploading: false, attachments: [{ type: "file", url: "https://cdn.test/a", size_bytes: 1 }],
          });
        });
        return () => h("div", slots.default?.());
      },
    });
    const wrapper = mount(withComposerChat(chat, () => h(defineComponent({
      setup() {
        provideExtensions({ "chatom.attachments.input": Row });
        return () => h(MessageInput, { key: channelId.value, channelId: channelId.value, draftAdapter: adapter, beforeSend });
      },
    }))));

    await wrapper.get("textarea").setValue("keep me");
    await wrapper.get("form").trigger("submit");
    await flush();
    expect(wrapper.text()).toContain("Could not prepare the message");
    expect(wrapper.get("textarea").element.value).toBe("keep me");
    expect(cleared).not.toHaveBeenCalled();
    await wrapper.get("form").trigger("submit");
    await flush();
    const attempt = required(beforeSend.mock.calls[1]?.[0]);
    expect(attempt.input.attachments).toHaveLength(1);
    channelId.value = "b";
    await nextTick();
    expect(attempt.signal.aborted).toBe(true);
    next.resolve(undefined);
    await flush();

    expect(calls).toEqual([]);
    expect(chat.store.messages("a")).toEqual([]);
    expect(records.get("a")?.text).toBe("keep me");
    expect(cleared).not.toHaveBeenCalled();
    wrapper.unmount();
    chat.disconnect();
  });

  it.each(["close", "switch", "revoke"] as const)("fences a late ACK after %s", async (action) => {
    const response = deferred<Response>();
    const { chat, transport } = makeChat(() => response.promise, { userId: "42", generateId: () => "send-a" });
    const { adapter, controller, records } = draftStore({ b: { text: "stored b", revision: "b0" } });
    const channelId = ref("a");
    const wrapper = mount(withComposerChat(chat, () => h(MessageInput, {
      key: channelId.value, channelId: channelId.value, draftAdapter: adapter,
    })));
    await wrapper.get("textarea").setValue("draft a");
    await wrapper.get("form").trigger("submit");
    await flush();
    expect(chat.store.messages("a")[0]?._local?.clientMessageId).toBe("send-a");
    if (action === "close") wrapper.unmount();
    if (action === "switch") {
      channelId.value = "b";
      await nextTick();
      await flush();
      await wrapper.get("textarea").setValue("new b");
    }
    if (action === "revoke") controller.abort();

    const ack = serverMessage({ id: "ack-a", channel_id: "a", client_message_id: "send-a" });
    transport.emit(channelName("a"), "message.created", eventEnvelope("message.created", {
      id: "notice-ack-a",
      data: { ...ack, content: { type: "doc", schemaVersion: 1, content: [] } },
      chatomrevision: 1, chatomposition: 1,
    }));
    response.resolve(new Response(JSON.stringify(ack), { status: 201 }));
    await flush();
    expect(adapter.clear).toHaveBeenCalledTimes(action === "revoke" ? 0 : 1);
    expect(records.has("a")).toBe(action === "revoke");
    if (action === "switch") expect(wrapper.get("textarea").element.value).toBe("new b");
    if (action !== "close") wrapper.unmount();
    chat.disconnect();
  });

  it("retains one retry with the exact body after transport failure and CAS protects a newer equal text", async () => {
    const first = deferred<Response>();
    const second = deferred<Response>();
    const requests: string[] = [];
    const { chat } = makeChat((_url, init) => {
      if (typeof init?.body === "string") requests.push(init.body);
      return requests.length === 1 ? first.promise : second.promise;
    }, { userId: "42", generateId: () => "retry-1" });
    const { adapter, records } = draftStore();
    const wrapper = mount(withComposerChat(chat, () => h(MessageInput, { channelId: "a", draftAdapter: adapter })));
    await wrapper.get("textarea").setValue("same");
    await wrapper.get("form").trigger("submit");
    await flush();
    first.reject(new Error("response lost"));
    await flush();

    expect(chat.store.messages("a")).toHaveLength(1);
    expect(chat.store.messages("a")[0]?._local?.status).toBe("failed");
    expect(adapter.clear).not.toHaveBeenCalled();
    await wrapper.get("form").trigger("submit");
    expect(requests).toHaveLength(1);

    records.set("a", { text: "same", revision: "other-window" });
    const retry = required(chat.channel("a").retry("retry-1"));
    second.resolve(new Response(JSON.stringify(serverMessage({
      id: "ack-a", channel_id: "a", client_message_id: "retry-1", body: "same",
    })), { status: 201 }));
    await retry.result;
    await flush();
    expect(requests).toEqual([requests[0], requests[0]]);
    expect(adapter.clear).toHaveBeenCalledWith("a", "revision-1");
    expect(records.get("a")).toEqual({ text: "same", revision: "other-window" });
    expect(wrapper.text()).toContain("Load saved draft");
    expect(wrapper.get("textarea").element.value).toBe("same");
    wrapper.unmount();
    chat.disconnect();
  });

  it("waits for the matching server ACK after an empty POST response", async () => {
    const { fetch } = makeFetch([{ status: 204 }]);
    const { chat, transport } = makeChat(fetch, { userId: "42", generateId: () => "expected-key" });
    const { adapter } = draftStore();
    const wrapper = mount(withComposerChat(chat, () => h(MessageInput, { channelId: "a", draftAdapter: adapter })));
    await wrapper.get("textarea").setValue("pending");
    await wrapper.get("form").trigger("submit");
    await flush();
    expect(adapter.clear).not.toHaveBeenCalled();

    transport.emit(channelName("a"), "message.created", eventEnvelope("message.created", {
      id: "notice-other",
      data: serverMessage({ id: "other", channel_id: "a", client_message_id: "unrelated-key", content: {
        type: "doc", schemaVersion: 1, content: [],
      } }),
      chatomrevision: 1, chatomposition: 1,
    }));
    await flush();
    expect(adapter.clear).not.toHaveBeenCalled();
    transport.emit(channelName("a"), "message.created", eventEnvelope("message.created", {
      id: "notice-ack",
      data: serverMessage({ id: "ack", channel_id: "a", client_message_id: "expected-key", content: {
        type: "doc", schemaVersion: 1, content: [],
      } }),
      chatomrevision: 1, chatomposition: 2,
    }));
    await flush();
    expect(adapter.clear).toHaveBeenCalledWith("a", "revision-1");
    expect(wrapper.get("textarea").element.value).toBe("");
    wrapper.unmount();
    chat.disconnect();
  });

  it.each([
    { clientSpace: "one", chatSpace: undefined, expected: "one" },
    { clientSpace: "one", chatSpace: "two", expected: "two" },
    { clientSpace: undefined, chatSpace: undefined, expected: undefined },
  ])("uses the effective space $expected for REST and ACKs", async ({ clientSpace, chatSpace, expected }) => {
    const { fetch, calls } = makeFetch([{ status: 204 }, { json: recovery([], null, "a") }]);
    const transport = new FakeTransport();
    const client = new ChatomClient({
      baseUrl: "https://app.test/api/v1/chatom", fetch,
      ...(clientSpace !== undefined ? { space: clientSpace } : {}),
    });
    const chat = new ChatomChat({
      client, transport, userId: "42", generateId: () => "scoped-ack",
      ...(chatSpace !== undefined ? { space: chatSpace } : {}),
    });
    chat.connect();
    const { adapter, records } = draftStore();
    const wrapper = mount(withComposerChat(chat, () => h(MessageInput, { channelId: "a", draftAdapter: adapter })));
    await wrapper.get("textarea").setValue("scoped draft");
    await wrapper.get("form").trigger("submit");
    await flush();
    const route = channelName("a", expected);
    expect(new URL(required(calls[0]).url).searchParams.get("space")).toBe(expected ?? null);
    expect(transport.hasSubscription(route)).toBe(true);
    const ack = eventEnvelope("message.created", {
      ...serverMessage({ id: "confirmed", channel_id: "a", client_message_id: "scoped-ack" }),
      content: { type: "doc", schemaVersion: 1, content: [] },
    });
    const foreign = { ...ack, chatomspace: "foreign", chatomposition: 1, chatomrevision: 1 };
    transport.emit(route, "message.created", foreign);
    chat.channel("a").applyEvent("message.created", foreign);
    await flush();
    expect(adapter.clear).not.toHaveBeenCalled();
    expect(chat.store.messages("a").some(({ id }) => id === "confirmed")).toBe(false);
    expect(records.get("a")?.text).toBe("scoped draft");
    expect(wrapper.get("textarea").element.value).toBe("scoped draft");
    wrapper.unmount();

    const own = { ...foreign, chatomspace: expected ?? "default" };
    transport.emit(route, "message.created", own);
    transport.emit(route, "message.created", own);
    await flush();
    expect(adapter.clear).toHaveBeenCalledOnce();
    expect(adapter.clear).toHaveBeenCalledWith("a", "revision-1");
    expect(records.has("a")).toBe(false);
    await chat.channel("a").watch();
    expect(new URL(required(calls[1]).url).searchParams.get("space")).toBe(expected ?? null);
    chat.disconnect();
  });

  it("reclaims 80 empty scopes after unmount and shares a scope while another panel is open", async () => {
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "42" });
    const beforeSend = () => Promise.resolve();
    let lastScope: object | undefined;
    const Row = defineComponent({
      setup(_props, { slots }) {
        const scope = inject<ComputedRef<object>>(Symbol.for("chatom.composer.staging.v1"));
        lastScope = scope?.value;
        return () => h("div", slots.default?.());
      },
    });
    const Host = (id: string) => defineComponent({
      setup() {
        provideExtensions({ "chatom.attachments.input": Row });
        return () => h(MessageInput, { channelId: id, beforeSend });
      },
    });
    const open = (id: string) => mount(withComposerChat(chat, () => h(Host(id))));
    const opened = new Map<string, object>();
    for (let index = 0; index < 80; index++) {
      const id = String(index);
      const panel = open(id);
      opened.set(id, required(lastScope));
      panel.unmount();
    }
    await flush();
    for (const [id, original] of opened) {
      const first = open(id);
      const fresh = required(lastScope);
      expect(fresh).not.toBe(original);
      const second = open(id);
      expect(lastScope).toBe(fresh);
      first.unmount();
      const third = open(id);
      expect(lastScope).toBe(fresh);
      second.unmount();
      third.unmount();
    }
    chat.disconnect();
  });

  it("allows send after a draft storage failure without clearing an unknown revision", async () => {
    const { fetch, calls } = makeFetch([{
      status: 201, json: serverMessage({ id: "ack", channel_id: "a", client_message_id: "unsaved" }),
    }]);
    const { chat } = makeChat(fetch, { userId: "42", generateId: () => "unsaved" });
    const { adapter } = draftStore();
    adapter.save.mockRejectedValue(new Error("offline"));
    const beforeSend = vi.fn<(attempt: ComposerSendAttempt) => Promise<void>>(() => Promise.resolve());
    const wrapper = mount(withComposerChat(chat, () => h(MessageInput, { channelId: "a", draftAdapter: adapter, beforeSend })));
    await wrapper.get("textarea").setValue("only in this form");
    await wrapper.get("form").trigger("submit");
    await flush();
    expect(calls).toHaveLength(1);
    expect(required(beforeSend.mock.calls[0]?.[0]).snapshot).toBeNull();
    expect(wrapper.text()).toContain("Could not save your draft");
    expect(wrapper.get("textarea").element.value).toBe("only in this form");
    expect(adapter.clear).not.toHaveBeenCalled();
    wrapper.unmount();
    chat.disconnect();
  });
});
