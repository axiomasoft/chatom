import { describe, expect, it, vi } from "vitest";
import { defineComponent, h, nextTick, ref, type Component } from "vue";
import { mount } from "@vue/test-utils";
import { ChatProvider, MessageInput, MessageItem, provideExtensions, type ExtensionRegistry } from "@axiomasoft/chatom/vue";
import type { ChatomChat } from "@axiomasoft/chatom";
import { attachments } from "../index.js";
import { useAttachments } from "../useAttachments.js";
import { flush, makeChat, makeFetch, serverMessage } from "./helpers.js";

const renderers = attachments().renderers as ExtensionRegistry;

/** Mount `inner` under a chat with the attachments module registered (or not). */
function withModule(chat: ChatomChat, inner: () => unknown, registered = true) {
  return mount(defineComponent({
    setup() {
      if (registered) provideExtensions(renderers);
      return () => h(ChatProvider, { chat } as never, { default: inner });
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
