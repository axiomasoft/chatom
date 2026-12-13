import { eventEnvelope } from "../../core/__tests__/eventEnvelope.js";
import { describe, expect, it } from "vitest";
import { defineComponent, h, nextTick, ref, type Component } from "vue";
import { mount } from "@vue/test-utils";
import type { ChatomChat } from "@axiomasoft/chatom";
import { channelName } from "@axiomasoft/chatom";
import {
  BASE,
  channelPage,
  channelRecord,
  flush,
  makeChat,
  makeFetch,
  page,
  recovery,
  serverMessage,
} from "./helpers.js";
import ChatProvider from "../components/ChatProvider.vue";
import { useChannels } from "../composables/useChannels.js";
import { useMessages } from "../composables/useMessages.js";
import { useChatom } from "../composables/useChatom.js";
import { useReadReceipts } from "../composables/useReadReceipts.js";

/**
 * Mount `child` (which consumes the composables via `inject`) under a real
 * `ChatProvider` parent. `provide`/`inject` cannot resolve within the SAME
 * component instance, so the consumer must be a descendant of the provider.
 */
function mountUnderChat(chat: ChatomChat, child: Component) {
  return mount(
    defineComponent({
      setup() {
        return () =>
          h(ChatProvider, { chat } as never, { default: () => h(child) });
      },
    }),
  );
}

describe("useChatom", () => {
  it("throws a clear error when no chat is provided", () => {
    const Comp = defineComponent({
      setup() {
        useChatom();
        return () => h("div");
      },
    });
    expect(() => mount(Comp)).toThrow(/No ChatomChat provided/);
  });
});

describe("useChannels", () => {
  it("keeps a channel reload pending when the initial request fails late", async () => {
    let fail!: (error: Error) => void;
    let finish!: (response: Response) => void;
    const initial = new Promise<Response>((_, reject) => { fail = reject; });
    const next = new Promise<Response>((resolve) => { finish = resolve; });
    let calls = 0;
    const { chat } = makeChat(() => ++calls === 1 ? initial : next);
    let api!: ReturnType<typeof useChannels>;
    const wrapper = mountUnderChat(chat, defineComponent({
      setup() {
        api = useChannels();
        return () => h("div");
      },
    }));
    const pending = api.reload();
    fail(new Error("obsolete"));
    await flush();
    expect(api.loading.value).toBe(true);
    expect(api.error.value).toBeNull();
    finish(new Response(JSON.stringify(channelPage([]))));
    await pending;
    expect(api.loading.value).toBe(false);
    expect(api.error.value).toBeNull();
    wrapper.unmount();
    chat.disconnect();
  });

  it("loads the channel list and reacts to store changes", async () => {
    const { fetch } = makeFetch([
      { json: channelPage([channelRecord("a", "Alpha")]) },
    ]);
    const { chat } = makeChat(fetch);

    const Child = defineComponent({
      setup() {
        const { channels } = useChannels();
        return () => h("div", channels.value.map((c) => c.id).join(","));
      },
    });

    const wrapper = mountUnderChat(chat, Child);
    await flush();
    await nextTick();
    expect(wrapper.text()).toBe("a");

    // A new channel pushed into the store appears reactively.
    chat.store.upsertChannel(
      channelRecord("b", "Beta") as unknown as Parameters<
        typeof chat.store.upsertChannel
      >[0],
    );
    await nextTick();
    expect(wrapper.text()).toBe("a,b");
  });
});

describe("useReadReceipts", () => {
  it("reads typed member keys and reacts to reads and user changes", async () => {
    const { fetch } = makeFetch([]);
    const { chat } = makeChat(fetch);
    chat.store.applyMemberAdded("c", { type: "user", id: "42" }, "member");
    chat.store.applyMemberAdded("c", { type: "user", id: "43" }, "member");
    chat.store.applyMessageRead("c", "42", null, 7);
    chat.store.applyMessageRead("c", "43", null, 3);
    const userId = ref<string | undefined>("42");
    const Child = defineComponent({
      setup() {
        const { unreadCount } = useReadReceipts("c", userId);
        return () => h("div", String(unreadCount.value));
      },
    });
    const wrapper = mountUnderChat(chat, Child);
    expect(wrapper.text()).toBe("7");
    chat.store.applyMessageRead("c", { type: "user", id: "42" }, "m5", 0);
    await nextTick();
    expect(wrapper.text()).toBe("0");
    userId.value = "43";
    await nextTick();
    expect(wrapper.text()).toBe("3");
    userId.value = undefined;
    await nextTick();
    expect(wrapper.text()).toBe("0");
    wrapper.unmount();
    chat.disconnect();
  });
});

describe("useMessages", () => {
  it("renders newest-first store messages and reacts to a realtime insert", async () => {
    const { fetch } = makeFetch([
      { json: recovery([serverMessage({ id: "m1" })]) },
    ]);
    const { chat, transport } = makeChat(fetch, { userId: "42" });

    const Child = defineComponent({
      setup() {
        const { messages } = useMessages("c");
        return () => h("div", messages.value.map((m) => m.id).join(","));
      },
    });

    const wrapper = mountUnderChat(chat, Child);
    await flush();
    await nextTick();
    expect(wrapper.text()).toBe("m1");

    transport.emit(channelName("c"), "message.created", eventEnvelope("message.created", {
      id: "m2",
      channel_id: "c",
      sender: { type: "user", id: "99" },
      type: "regular",
      body: "yo",
      chatomrevision: 1,
      chatomposition: 2,
    }));
    await nextTick();
    expect(wrapper.text()).toBe("m2,m1");
  });

  it("loadMore stitches the next page via the cursor", async () => {
    const { fetch, calls } = makeFetch([
      {
        json: recovery(
          [serverMessage({ id: "m3", created_at: "2026-06-30T10:03:00.000Z" })],
          "CURSOR2",
        ),
      },
      {
        json: page(
          [
            serverMessage({ id: "m2", created_at: "2026-06-30T10:02:00.000Z" }),
            serverMessage({ id: "m1", created_at: "2026-06-30T10:01:00.000Z" }),
          ],
          null,
        ),
      },
    ]);
    const { chat } = makeChat(fetch, { userId: "42" });

    let api: ReturnType<typeof useMessages> | null = null;
    const Child = defineComponent({
      setup() {
        api = useMessages("c");
        return () => h("div", required(required<ReturnType<typeof useMessages>>(api).messages).value.map((m) => m.id).join(","));
      },
    });

    const wrapper = mountUnderChat(chat, Child);
    await flush();
    await nextTick();
    expect(wrapper.text()).toBe("m3");
    expect(required(required<ReturnType<typeof useMessages>>(api).hasMore).value).toBe(true);

    const more = await required<ReturnType<typeof useMessages>>(api).loadMore();
    await nextTick();
    expect(more).toBe(true);
    expect(wrapper.text()).toBe("m3,m2,m1");
    expect(required(required<ReturnType<typeof useMessages>>(api).hasMore).value).toBe(false);

    const secondUrl = new URL(required(calls[1]).url);
    expect(secondUrl.searchParams.get("cursor")).toBe("CURSOR2");
    expect(required(calls[0]).url.startsWith(BASE)).toBe(true);
  });
});

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
