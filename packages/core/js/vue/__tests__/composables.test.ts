import { eventEnvelope } from "../../core/__tests__/eventEnvelope.js";
import { describe, expect, it, vi } from "vitest";
import { defineComponent, effectScope, h, nextTick, ref, type Component } from "vue";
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
import { useComposerDraft, type ComposerDraft, type ComposerDraftAdapter } from "../index.js";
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

describe("useComposerDraft", () => {
  it("isolates late loads and saves the outgoing editor on channel change and disposal", async () => {
    const channel = ref("a");
    let resolveA!: (draft: ComposerDraft | null) => void;
    const a = new Promise<ComposerDraft | null>((resolve) => { resolveA = resolve; });
    const records = new Map<string, ComposerDraft>();
    const adapter = {
      signal: new AbortController().signal,
      load: (id: string) => id === "a" ? a : Promise.resolve(records.get(id) ?? null),
      save: vi.fn<ComposerDraftAdapter["save"]>((id, text) => {
        const draft = { text, revision: `saved-${id}` };
        records.set(id, draft);
        return Promise.resolve({ kind: "saved", draft });
      }),
      clear: (): ReturnType<ComposerDraftAdapter["clear"]> => Promise.resolve({ kind: "cleared" }),
    };
    const scope = effectScope();
    const composer = required(scope.run(() => useComposerDraft(channel, adapter)));
    await flush();
    composer.text.value = "edited a";
    channel.value = "b";
    await flush();
    composer.text.value = "edited b";
    expect(await composer.flush()).toEqual({
      kind: "saved", snapshot: { channelId: "b", text: "edited b", revision: "saved-b" },
    });

    resolveA({ text: "old a", revision: "a0" });
    await flush();
    expect(composer.text.value).toBe("edited b");
    expect(adapter.save).toHaveBeenCalledWith("a", "edited a", "a0");

    composer.text.value = "new b";
    scope.stop();
    await flush();
    expect(adapter.save).toHaveBeenLastCalledWith("b", "new b", "saved-b");
  });

  it("resolves both CAS choices, exposes failures, and lets the user retry a failed write", async () => {
    let record: ComposerDraft | null = null;
    let fail = false;
    let revision = 0;
    const controller = new AbortController();
    const adapter: ComposerDraftAdapter = {
      signal: controller.signal,
      load: () => Promise.resolve(record),
      save: vi.fn<ComposerDraftAdapter["save"]>((_id, text, expected) => {
        if (fail) return Promise.reject(new Error("storage offline"));
        if ((record?.revision ?? null) !== expected) return Promise.resolve({ kind: "conflict", current: record });
        record = { text, revision: String(++revision) };
        return Promise.resolve({ kind: "saved", draft: record });
      }),
      clear: () => Promise.resolve({ kind: "cleared" }),
    };
    const firstScope = effectScope();
    const secondScope = effectScope();
    const first = required(firstScope.run(() => useComposerDraft("a", adapter)));
    const second = required(secondScope.run(() => useComposerDraft("a", adapter)));
    await flush();

    first.text.value = "first window";
    await first.flush();
    second.text.value = "second window";
    expect(await second.flush()).toEqual({ kind: "conflict" });
    await second.resolveConflict("use-current");
    expect(second.text.value).toBe("first window");

    first.text.value = "changed again";
    await first.flush();
    second.text.value = "my text";
    expect(await second.flush()).toEqual({ kind: "conflict" });
    fail = true;
    await second.resolveConflict("keep-local");
    expect(second.state.value.kind).toBe("error");
    expect(second.text.value).toBe("my text");

    fail = false;
    expect(await second.flush()).toEqual({ kind: "conflict" });
    await second.resolveConflict("keep-local");
    expect(record).toEqual({ text: "my text", revision: "3" });

    controller.abort();
    expect(second.text.value).toBe("");
    expect(await second.flush()).toEqual({ kind: "aborted" });
    firstScope.stop();
    secondScope.stop();
  });

  it("debounces writes and records a new revision after editing back to the same text", async () => {
    vi.useFakeTimers();
    const scope = effectScope();
    let revision = 0;
    const save = vi.fn<ComposerDraftAdapter["save"]>((_id, text) => Promise.resolve({
      kind: "saved", draft: { text, revision: String(++revision) },
    }));
    try {
      const composer = required(scope.run(() => useComposerDraft("a", {
        signal: new AbortController().signal,
        load: () => Promise.resolve({ text: "same", revision: "0" }),
        save,
        clear: () => Promise.resolve({ kind: "cleared" }),
      })));
      await vi.advanceTimersByTimeAsync(0);
      composer.text.value = "another value";
      await vi.advanceTimersByTimeAsync(299);
      expect(save).not.toHaveBeenCalled();
      composer.text.value = "same";
      await vi.advanceTimersByTimeAsync(300);
      expect(save).toHaveBeenCalledTimes(1);
      expect(save).toHaveBeenCalledWith("a", "same", "0");
      expect(await composer.flush()).toEqual({
        kind: "saved", snapshot: { channelId: "a", text: "same", revision: "1" },
      });
    } finally {
      scope.stop();
      vi.useRealTimers();
    }
  });
});
