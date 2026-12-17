import { describe, expect, it, vi } from "vitest";
import { defineComponent, h, nextTick, ref, type Component } from "vue";
import { mount } from "@vue/test-utils";
import {
  ChannelView, ChatProvider, MessageInput, MessageItem, provideExtensions,
  type ComposerBeforeSend, type ComposerDraftAdapter, type ComposerSendAttempt, type ExtensionRegistry,
} from "@axiomasoft/chatom/vue";
import type { ChatomChat } from "@axiomasoft/chatom";
import { attachments } from "../index.js";
import { useAttachments } from "../useAttachments.js";
import { flush, makeChat, makeFetch, serverMessage } from "./helpers.js";

const renderers = attachments().renderers as ExtensionRegistry;

/** Mount `inner` under a chat with the attachments module registered (or not). */
function withModule(chat: ChatomChat, inner: () => ReturnType<typeof h>, registered = true) {
  return mount(defineComponent({
    setup() {
      if (registered) provideExtensions(renderers);
      return () => h(ChatProvider, { chat } as never, { default: () => h("div", [inner()]) });
    },
  }));
}

/** The JSON body of a captured request. */
function sentJson(body: unknown): unknown {
  if (typeof body !== "string") throw new Error("Expected a JSON body.");
  return JSON.parse(body);
}

const uploaded = { json: { type: "image", url: "https://cdn/up.png", size_bytes: 1234, name: "up.png", meta: null }, status: 201 };

function choose(wrapper: ReturnType<typeof mount>, file: File) {
  const input = wrapper.find('input[type="file"]');
  Object.defineProperty(input.element, "files", { value: [file], configurable: true });
  return input.trigger("change");
}

describe("composer slot filled by the attachments module", () => {
  it("keeps concurrent uploads pending and discards an old upload after A to B to A", async () => {
    const responders: ((response: Response) => void)[] = [];
    const { chat } = makeChat(() => new Promise<Response>((resolve) => { responders.push(resolve); }));
    const channel = ref("a");
    let api!: ReturnType<typeof useAttachments>;
    const Probe = defineComponent({ setup() { api = useAttachments(channel); return () => h("span"); } });
    const wrapper = withModule(chat, () => h(Probe));
    const first = api.upload(new File(["a"], "first.txt"));
    const second = api.upload(new File(["b"], "second.txt"));
    await flush();
    const response = () => new Response(JSON.stringify({ type: "document", url: "https://cdn.test/file.txt", size_bytes: 1, name: "file.txt", meta: null }), { status: 201 });
    responders[0]?.(response());
    await first;
    expect(api.uploading.value).toBe(true);
    expect(api.staged.value).toHaveLength(1);
    channel.value = "b";
    channel.value = "a";
    responders[1]?.(response());
    await second;
    expect(api.staged.value).toHaveLength(0);
    expect(api.uploading.value).toBe(false);
    wrapper.unmount();
    chat.disconnect();
  });
  it("uploads a chosen file, stages a preview and folds it into the send body", async () => {
    const { fetch, calls } = makeFetch([uploaded, { status: 201, json: serverMessage({ id: "s1", client_message_id: "cmid-1", body: "" }) }]);
    const { chat } = makeChat(fetch, { userId: "42", generateId: () => "cmid-1" });
    const wrapper = withModule(chat, () => h(MessageInput, { channelId: "c" }));
    await nextTick();

    await choose(wrapper, new File([new Uint8Array([1, 2, 3])], "up.png", { type: "image/png" }));
    await flush();
    await nextTick();

    expect(calls.some((call) => call.method === "POST" && call.url.includes("/channels/c/attachments"))).toBe(true);
    expect(wrapper.find(".chatom-attachment-preview img").attributes("alt")).toBe("up.png");

    await wrapper.find("form").trigger("submit");
    await flush();
    await nextTick();

    const send = calls.find((call) => call.method === "POST" && new URL(call.url).pathname.endsWith("/channels/c/messages"));
    expect(send).toBeDefined();
    expect(sentJson(send?.body)).toMatchObject({ attachments: [{ type: "image", url: "https://cdn/up.png", size_bytes: 1234, name: "up.png" }] });
    expect(wrapper.find(".chatom-attachment-preview").exists()).toBe(false);
    expect(wrapper.find(".chatom-message-input__status").exists()).toBe(false);
  });

  it("opens the picker, previews a document, removes it and keeps drafting", async () => {
    const { fetch, calls } = makeFetch([{ json: { type: "document", url: "https://cdn.test/a.txt", name: "a.txt", size_bytes: 3, meta: null }, status: 201 }]);
    const { chat } = makeChat(fetch, { userId: "me" });
    const wrapper = withModule(chat, () => h(MessageInput, { channelId: "c" }));
    const input = wrapper.findComponent(MessageInput);
    const fileInput = input.find<HTMLInputElement>('input[type="file"]');
    const click = vi.spyOn(fileInput.element, "click").mockImplementation(() => undefined);
    await input.find('[aria-label="Attach a file"]').trigger("click");
    expect(click).toHaveBeenCalledOnce();

    await choose(input, new File(["abc"], "a.txt", { type: "text/plain" }));
    await flush();
    expect(input.find(".chatom-attachment-preview").text()).toContain("a.txt");
    expect(input.find(".chatom-attachment-preview img").exists()).toBe(false);
    // A staged file alone is sendable.
    expect(input.find<HTMLButtonElement>('[data-testid="composer-send"]').element.disabled).toBe(false);

    const revoke = vi.spyOn(URL, "revokeObjectURL");
    await input.find('[aria-label="Remove a.txt"]').trigger("click");
    expect(input.find(".chatom-attachment-preview").exists()).toBe(false);
    expect(revoke).toHaveBeenCalledOnce();
    revoke.mockRestore();
    expect(input.find<HTMLButtonElement>('[data-testid="composer-send"]').element.disabled).toBe(true);
    expect(calls).toHaveLength(1);
  });

  it("keeps going when an upload fails and does not stage the file", async () => {
    const { fetch } = makeFetch([{ status: 500 }]);
    const { chat } = makeChat(fetch, { userId: "me" });
    const wrapper = withModule(chat, () => h(MessageInput, { channelId: "c" }));
    await nextTick();

    await choose(wrapper, new File(["abc"], "a.txt"));
    await flush();

    expect(wrapper.find(".chatom-attachment-preview").exists()).toBe(false);
    expect(wrapper.find('[aria-label="Attach a file"]').attributes("disabled")).toBeUndefined();
  });

  it("is hidden by disableAttachments", () => {
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "me" });
    const wrapper = withModule(chat, () => h(MessageInput, { channelId: "c", disableAttachments: true }));
    expect(wrapper.find('[aria-label="Attach a file"]').exists()).toBe(false);
    expect(wrapper.find("textarea").exists()).toBe(true);
  });
});

function pending<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((accept) => { resolve = accept; });
  return { promise, resolve };
}

function uploadResponse(name: string): Response {
  return new Response(JSON.stringify({ ...uploaded.json, name, url: `https://cdn.test/${name}` }), { status: 201 });
}

function image(name: string): File {
  return new File([name], name, { type: "image/png" });
}

const previews = (wrapper: ReturnType<typeof mount>) =>
  wrapper.findAll(".chatom-attachment-preview img").map((preview) => preview.attributes("alt"));

const composerText = (wrapper: ReturnType<typeof mount>) => wrapper.get("textarea").element.value;

describe("managed composer staging with the attachments renderer", () => {
  it("restores A after A to B to A and panel close, including an upload completed while A is closed", async () => {
    const lateUpload = pending<Response>();
    const preparation = pending<undefined>();
    const routes: string[] = [];
    const { chat } = makeChat((url, init) => {
      const route = new URL(url).pathname;
      if (init?.method !== "POST" || !route.endsWith("/attachments")) {
        return Promise.resolve(new Response(JSON.stringify({ data: [], meta: {} })));
      }
      routes.push(route);
      if (routes.length === 2) return lateUpload.promise;
      return Promise.resolve(uploadResponse(route.includes("/channels/a/") ? "a.png" : "b.png"));
    }, { userId: "me" });
    const channel = ref("a");
    const beforeSend = vi.fn<ComposerBeforeSend>(() => preparation.promise);
    const create = vi.spyOn(URL, "createObjectURL")
      .mockReturnValueOnce("blob:a-first").mockReturnValueOnce("blob:b-first")
      .mockReturnValueOnce("blob:a-new").mockReturnValueOnce("blob:late-new");
    const revoke = vi.spyOn(URL, "revokeObjectURL");
    const mountPanel = () => withModule(chat, () => h(ChannelView, { channelId: channel.value, beforeSend }));
    const wrapper = mountPanel();
    let mounted = true;
    try {
      await wrapper.get("textarea").setValue("text A");
      await choose(wrapper, image("a.png"));
      await flush();
      expect(previews(wrapper)).toEqual(["a.png"]);
      await wrapper.get("form").trigger("submit");
      await flush();
      expect(beforeSend).toHaveBeenCalledOnce();
      await choose(wrapper, image("late.png"));
      await flush();
      channel.value = "b";
      await nextTick();
      expect(beforeSend.mock.calls[0]?.[0].signal.aborted).toBe(true);
      preparation.resolve(undefined);
      await flush();
      expect(chat.store.messages("a")).toEqual([]);
      expect(revoke.mock.calls).toEqual([["blob:a-first"]]);
      expect(composerText(wrapper)).toBe("");
      expect(previews(wrapper)).toEqual([]);
      await wrapper.get("textarea").setValue("text B");
      await choose(wrapper, image("b.png"));
      await flush();
      expect(previews(wrapper)).toEqual(["b.png"]);

      lateUpload.resolve(uploadResponse("late.png"));
      await flush();
      expect(previews(wrapper)).toEqual(["b.png"]);
      expect(create).toHaveBeenCalledTimes(2);
      channel.value = "a";
      await nextTick();
      expect(composerText(wrapper)).toBe("text A");
      expect(previews(wrapper)).toEqual(["a.png", "late.png"]);
      expect(create.mock.calls.map(([blob]) => (blob as File).name)).toEqual(["a.png", "b.png", "a.png", "late.png"]);
      expect(revoke.mock.calls).toEqual([["blob:a-first"], ["blob:b-first"]]);

      wrapper.unmount();
      mounted = false;
      expect(revoke.mock.calls).toEqual([["blob:a-first"], ["blob:b-first"], ["blob:a-new"], ["blob:late-new"]]);
      const reopened = mountPanel();
      try {
        expect(composerText(reopened)).toBe("text A");
        expect(previews(reopened)).toEqual(["a.png", "late.png"]);
        channel.value = "b";
        await nextTick();
        expect(composerText(reopened)).toBe("text B");
        expect(previews(reopened)).toEqual(["b.png"]);
      } finally {
        reopened.unmount();
      }
      expect(routes.map((route) => route.split("/").at(-2))).toEqual(["a", "a", "b"]);
      expect(beforeSend).toHaveBeenCalledOnce();
    } finally {
      if (mounted) wrapper.unmount();
      create.mockRestore();
      revoke.mockRestore();
      chat.disconnect();
    }
  });

  it("keeps staged files on hook rejection and unmount, then consumes only captured files at dispatch", async () => {
    const cancelled = pending<undefined>();
    const allowed = pending<undefined>();
    const beforeSend = vi.fn<(attempt: ComposerSendAttempt) => Promise<void>>()
      .mockRejectedValueOnce(new Error("unavailable"))
      .mockReturnValueOnce(cancelled.promise)
      .mockReturnValueOnce(allowed.promise);
    const { fetch, calls } = makeFetch([
      uploaded,
      { status: 201, json: { ...uploaded.json, url: "https://cdn/added.png", name: "added.png" } },
      { status: 500 },
      { status: 201, json: serverMessage({ id: "confirmed", client_message_id: "send-3", body: "original" }) },
    ]);
    let id = 0;
    const { chat } = makeChat(fetch, { userId: "me", generateId: () => `send-${String(++id)}` });
    const mountInput = () => withModule(chat, () => h(MessageInput, { channelId: "c", beforeSend }));
    const sent = () => calls.filter(({ url }) => new URL(url).pathname.endsWith("/messages"));
    const first = mountInput();
    await first.get("textarea").setValue("original");
    await choose(first, image("up.png"));
    await flush();
    await first.get("form").trigger("submit");
    await flush();
    expect(first.text()).toContain("Could not prepare the message");
    expect(previews(first)).toEqual(["up.png"]);
    expect(composerText(first)).toBe("original");
    expect(sent()).toEqual([]);
    expect(chat.store.messages("c")).toEqual([]);

    await first.get("form").trigger("submit");
    await flush();
    first.unmount();
    expect(beforeSend.mock.calls[1]?.[0].signal.aborted).toBe(true);
    cancelled.resolve(undefined);
    await flush();
    expect(sent()).toEqual([]);
    expect(chat.store.messages("c")).toEqual([]);

    const second = mountInput();
    try {
      expect(previews(second)).toEqual(["up.png"]);
      await second.get("form").trigger("submit");
      await flush();
      await choose(second, image("added.png"));
      await second.get("textarea").setValue("added while waiting");
      await flush();
      expect(previews(second)).toEqual(["up.png", "added.png"]);
      expect(sent()).toEqual([]);
      const revokedPreviews = vi.spyOn(URL, "revokeObjectURL");
      try {
        allowed.resolve(undefined);
        await flush();
        expect(revokedPreviews).toHaveBeenCalledOnce();
      } finally {
        revokedPreviews.mockRestore();
      }
      expect(previews(second)).toEqual(["added.png"]);
      expect(composerText(second)).toBe("added while waiting");
      const attempt = beforeSend.mock.calls[2]?.[0];
      expect(attempt?.input).toMatchObject({ body: "original", attachments: [{ url: "https://cdn/up.png" }] });
      expect(sentJson(sent()[0]?.body)).toEqual(attempt?.input);
      expect(chat.store.messages("c")[0]?._local?.status).toBe("failed");

      await chat.channel("c").retry("send-3")?.result;
      await flush();
      expect(sent().map(({ body }) => sentJson(body))).toEqual([attempt?.input, attempt?.input]);
      expect(beforeSend).toHaveBeenCalledTimes(3);
      expect(previews(second)).toEqual(["added.png"]);
      expect(composerText(second)).toBe("added while waiting");
    } finally {
      second.unmount();
      chat.disconnect();
    }
  });

  it.each(["adapter", "hook only"] as const)("shares an atomic preparation across panels with %s", async (mode) => {
    const cancelled = pending<undefined>();
    const accepted = pending<undefined>();
    const beforeSend = vi.fn<ComposerBeforeSend>()
      .mockReturnValueOnce(cancelled.promise).mockReturnValueOnce(accepted.promise).mockResolvedValue(undefined);
    const authorization = new AbortController();
    const clear = vi.fn(() => Promise.resolve({ kind: "cleared" } as const));
    let revision = 0;
    const draftAdapter: ComposerDraftAdapter | undefined = mode === "adapter" ? {
      signal: authorization.signal,
      load: () => Promise.resolve(null),
      save: (_channel, text) => Promise.resolve({ kind: "saved", draft: { text, revision: String(++revision) } }),
      clear,
    } : undefined;
    const { fetch, calls } = makeFetch([
      uploaded,
      { status: 201, json: serverMessage({ id: "sent", client_message_id: "attempt-2" }) },
      { status: 201, json: serverMessage({ id: "next", client_message_id: "attempt-3" }) },
    ]);
    let id = 0;
    const { chat } = makeChat(fetch, { userId: "me", generateId: () => `attempt-${String(++id)}` });
    const open = () => withModule(chat, () => h(MessageInput, { channelId: "c", beforeSend, draftAdapter }));
    const first = open();
    const second = open();
    const sends = () => calls.filter(({ url }) => url.endsWith("/channels/c/messages"));
    await first.get("textarea").setValue("shared text");
    await choose(first, image("up.png"));
    await flush();
    expect(composerText(second)).toBe("shared text");
    expect(previews(second)).toEqual(["up.png"]);
    await first.get("form").trigger("submit");
    await second.get("form").trigger("submit");
    await flush();
    expect(beforeSend).toHaveBeenCalledOnce();
    expect(sends()).toEqual([]);
    first.unmount();
    expect(beforeSend.mock.calls[0]?.[0].signal.aborted).toBe(true);

    await second.get("form").trigger("submit");
    await flush();
    expect(beforeSend).toHaveBeenCalledTimes(2);
    accepted.resolve(undefined);
    await flush();
    expect(sends()).toHaveLength(1);
    expect(composerText(second)).toBe("");
    expect(previews(second)).toEqual([]);
    expect(clear).toHaveBeenCalledTimes(draftAdapter ? 1 : 0);

    cancelled.resolve(undefined);
    await flush();
    expect(sends()).toHaveLength(1);
    expect(clear).toHaveBeenCalledTimes(draftAdapter ? 1 : 0);
    expect(sentJson(sends()[0]?.body)).toMatchObject({
      body: "shared text", client_message_id: "attempt-2", attachments: [{ name: "up.png" }],
    });
    await second.get("textarea").setValue("next text");
    await second.get("form").trigger("submit");
    await flush();
    expect(sends()).toHaveLength(2);
    expect(sentJson(sends()[1]?.body)).toEqual({ body: "next text", client_message_id: "attempt-3" });
    second.unmount();
    chat.disconnect();
  });

  it.each(["actor", "logout"] as const)("purges previews and fences pending uploads and preparation on %s", async (change) => {
    const lateUpload = pending<Response>();
    const preparation = pending<undefined>();
    const authorization = new AbortController();
    const beforeSend = vi.fn<ComposerBeforeSend>(() => preparation.promise);
    const draftAdapter: ComposerDraftAdapter | undefined = change === "logout" ? {
      signal: authorization.signal,
      load: () => Promise.resolve(null),
      save: (_channel, text) => Promise.resolve({ kind: "saved", draft: { text, revision: "1" } }),
      clear: vi.fn(() => Promise.resolve({ kind: "cleared" } as const)),
    } : undefined;
    const methods: string[] = [];
    let uploadSignal: AbortSignal | undefined;
    const { chat } = makeChat((url, init) => {
      methods.push(new URL(url).pathname.split("/").at(-1) ?? "");
      if (methods.length === 1) return Promise.resolve(uploadResponse("ready.png"));
      uploadSignal = init?.signal ?? undefined;
      return lateUpload.promise;
    }, { userId: "first" });
    const mountInput = () => withModule(chat, () => h(MessageInput, { channelId: "c", beforeSend, draftAdapter }));
    const wrapper = mountInput();
    let mounted = true;
    const revoke = vi.spyOn(URL, "revokeObjectURL");
    try {
      await choose(wrapper, image("ready.png"));
      await flush();
      await wrapper.get("textarea").setValue("private text");
      await wrapper.get("form").trigger("submit");
      await flush();
      await choose(wrapper, image("pending.png"));
      await flush();
      expect(previews(wrapper)).toEqual(["ready.png"]);
      expect(beforeSend).toHaveBeenCalledOnce();

      if (change === "actor") chat.setUser("second");
      else authorization.abort();
      expect(beforeSend.mock.calls[0]?.[0].signal.aborted).toBe(true);
      expect(uploadSignal?.aborted).toBe(true);
      expect(revoke).toHaveBeenCalledOnce();
      lateUpload.resolve(uploadResponse("pending.png"));
      preparation.resolve(undefined);
      await flush();
      expect(previews(wrapper)).toEqual([]);
      expect(composerText(wrapper)).toBe("");
      expect(methods).toEqual(["attachments", "attachments"]);
      expect(chat.store.messages("c")).toEqual([]);
      expect(wrapper.get("textarea").element.disabled).toBe(change === "logout");
      wrapper.unmount();
      mounted = false;

      const reopened = mountInput();
      try {
        expect(previews(reopened)).toEqual([]);
        expect(composerText(reopened)).toBe("");
      } finally {
        reopened.unmount();
      }
    } finally {
      if (mounted) wrapper.unmount();
      revoke.mockRestore();
      chat.disconnect();
    }
  });
});

describe("file list slot filled by the attachments module", () => {
  const files = [{ type: "document", url: "https://cdn/y.pdf", size_bytes: 1048576, name: "y.pdf", meta: null }] as const;

  it("renders the files of a message row", () => {
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "me" });
    const message = serverMessage({ id: "m1", attachments: [...files] });
    const wrapper = withModule(chat, () => h(MessageItem, { message }));
    expect(wrapper.find(".chatom-attachment--file").text()).toContain("y.pdf");
  });

  it("renders no file list without the module and does not throw", () => {
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "me" });
    const message = serverMessage({ id: "m1", attachments: [...files] });
    const wrapper = withModule(chat, () => h(MessageItem, { message }), false);
    expect(wrapper.find(".chatom-attachments").exists()).toBe(false);
    expect(wrapper.text()).toContain("hi");
  });
});

describe("module registration", () => {
  it("registers the image node and both core slots", () => {
    const plugin = attachments();
    expect(Object.keys(plugin.renderers ?? {}).sort()).toEqual(["chatom.attachments.files", "chatom.attachments.input", "chatom.image"]);
    const renderer: Component | undefined = plugin.renderers?.["chatom.attachments.input"];
    expect(renderer).toBeDefined();
  });
});
