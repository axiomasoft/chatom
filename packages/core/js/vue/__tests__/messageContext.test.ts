/**
 * Slice 7b tests — message-context threading to extension renderers.
 *
 * `ChatomContent` threads the owning message's `(channelId, messageId)` down to
 * EXTENSION renderers — both as props AND via the `injectMessageContext()` seam —
 * so a stateful renderer (the upcoming PollRenderer) can build its
 * `useExtensionAction(channelId, messageId, instanceId)` target with no host shim.
 *
 * Asserts the contract end-to-end (reusing the Slice-5/6 harness):
 *  - an extension renderer receives `channelId`/`messageId`/`instanceId` as PROPS;
 *  - `injectMessageContext()` inside an extension renderer yields the same ids;
 *  - base nodes (paragraph/text) render unchanged and carry NO context props;
 *  - a standalone document (no ids passed) yields the EMPTY context (`""`/`""`);
 *  - the threaded one-arg `useExtensionAction(instanceId)` drives the real
 *    optimistic→POST→reconcile path with the ids the walker provided.
 */
import { describe, expect, it } from "vitest";
import { defineComponent, h, type Component } from "vue";
import { mount } from "@vue/test-utils";
import type {
  ChatomChat,
  MessageDocument,
  MessageExtension,
} from "@axiomasoft/chatom";
import ChatomContent from "../content/ChatomContent.vue";
import { provideExtensions, injectMessageContext } from "../content/nodes.js";
import { useExtensionAction } from "../composables/useExtensionAction.js";
import ChatProvider from "../components/ChatProvider.vue";
import { makeChat, makeFetch, serverMessage } from "./helpers.js";

/** A doc with one extension node carrying the given attrs. */
function extensionDoc(attrs: Record<string, unknown>): MessageDocument {
  return {
    schemaVersion: 1,
    type: "doc",
    content: [{ type: "extension", attrs } as never],
  };
}

const COUNTER_ATTRS = {
  status: "ok",
  reason: null,

  ext: "test.counter",
  instanceId: "ext-1",
  version: 1,
  data: { count: 0 },
  fallbackText: "🔢",
};

describe("ChatomContent — message context threading (Slice 7b)", () => {
  it("passes channelId/messageId/instanceId as PROPS to the extension renderer", () => {
    const seen: Record<string, unknown> = {};
    const Probe: Component = defineComponent({
      props: {
        node: { type: Object, required: true },
        channelId: { type: String, default: undefined },
        messageId: { type: String, default: undefined },
        instanceId: { type: String, default: undefined },
      },
      setup(props) {
        seen.channelId = props.channelId;
        seen.messageId = props.messageId;
        seen.instanceId = props.instanceId;
        return () => h("div", { class: "probe" });
      },
    });

    const Host = defineComponent({
      setup() {
        provideExtensions({ "test.counter": Probe });
        return () =>
          h(ChatomContent, {
            doc: extensionDoc(COUNTER_ATTRS),
            channelId: "chan-9",
            messageId: "msg-42",
          });
      },
    });
    mount(Host);

    expect(seen.channelId).toBe("chan-9");
    expect(seen.messageId).toBe("msg-42");
    expect(seen.instanceId).toBe("ext-1");
  });

  it("exposes the same ids via injectMessageContext() inside an extension renderer", () => {
    let resolved!: { channelId: string; messageId: string };
    const Probe: Component = defineComponent({
      props: { node: { type: Object, required: true } },
      setup() {
        const ctx = injectMessageContext();
        resolved = ctx.value;
        return () => h("div", { class: "probe" });
      },
    });

    const Host = defineComponent({
      setup() {
        provideExtensions({ "test.counter": Probe });
        return () =>
          h(ChatomContent, {
            doc: extensionDoc(COUNTER_ATTRS),
            channelId: "chan-9",
            messageId: "msg-42",
          });
      },
    });
    mount(Host);

    expect(resolved.channelId).toBe("chan-9");
    expect(resolved.messageId).toBe("msg-42");
  });

  it("yields the EMPTY context for a standalone document (no ids passed)", () => {
    let resolved!: { channelId: string; messageId: string };
    const Probe: Component = defineComponent({
      props: {
        node: { type: Object, required: true },
        channelId: { type: String, default: undefined },
        messageId: { type: String, default: undefined },
      },
      setup(props) {
        resolved = injectMessageContext().value;
        // Props are also empty-string, not the literal channel/message id.
        expect(props.channelId).toBe("");
        expect(props.messageId).toBe("");
        return () => h("div", { class: "probe" });
      },
    });

    const Host = defineComponent({
      setup() {
        provideExtensions({ "test.counter": Probe });
        return () => h(ChatomContent, { doc: extensionDoc(COUNTER_ATTRS) });
      },
    });
    mount(Host);

    expect(resolved.channelId).toBe("");
    expect(resolved.messageId).toBe("");
  });

  it("injectMessageContext() outside any ChatomContent returns the empty context", () => {
    let resolved!: { channelId: string; messageId: string };
    const Standalone = defineComponent({
      setup() {
        resolved = injectMessageContext().value;
        return () => h("div");
      },
    });
    mount(Standalone);
    expect(resolved).toEqual({ channelId: "", messageId: "" });
  });

  it("does NOT add context props to base nodes — paragraph/text render unchanged", () => {
    const doc: MessageDocument = {
      schemaVersion: 1,
      type: "doc",
      content: [
        {
          type: "paragraph",
          content: [{ type: "text", text: "Hello world" }],
        } as never,
      ],
    };
    const wrapper = mount(ChatomContent, {
      props: { doc, channelId: "chan-9", messageId: "msg-42" },
    });
    // Base text still renders its content, and the threaded ids do not leak into
    // the DOM as attributes on the base nodes.
    expect(wrapper.text()).toContain("Hello world");
    expect(wrapper.html()).not.toContain("chan-9");
    expect(wrapper.html()).not.toContain("msg-42");
  });
});

describe("useExtensionAction — threaded one-arg form (Slice 7b)", () => {
  function seedCounter(chat: ChatomChat, count = 0): void {
    const ext: MessageExtension = {
      status: "ok",
      reason: null,

      type: "test.counter",
      version: 1,
      instanceId: "ext-1",
      fallbackText: "🔢",
      data: { count },
    };
    chat.store.upsertMessage(
      serverMessage({ id: "m-1", channel_id: "c", nodes: [ext] }),
    );
  }

  function extData(chat: ChatomChat): Record<string, unknown> | undefined {
    return chat.store
      .messages("c")
      .find((m) => m.id === "m-1")
      ?.nodes?.find((e) => e.instanceId === "ext-1")?.data;
  }

  it("dispatches the action using the channel/message ids from ChatomContent (no host shim)", async () => {
    const { fetch, calls } = makeFetch([{ json: { data: { count: 10 } } }]);
    const { chat } = makeChat(fetch, { userId: "u-me" });
    seedCounter(chat, 3);

    let api!: ReturnType<typeof useExtensionAction>;

    // A renderer that drives the action via the THREADED one-arg form: it never
    // sees channel/message ids — they come from injectMessageContext().
    const Renderer: Component = defineComponent({
      props: {
        node: { type: Object, required: true },
        instanceId: { type: String, default: undefined },
      },
      setup(props) {
        api = useExtensionAction(props.instanceId ?? "");
        return () => h("div", { class: "renderer" });
      },
    });

    const Host = defineComponent({
      setup() {
        provideExtensions({ "test.counter": Renderer });
        return () =>
          h(ChatProvider, { chat } as never, {
            default: () =>
              h(ChatomContent, {
                doc: extensionDoc(COUNTER_ATTRS),
                nodes: chat.store.messages("c")[0]?.nodes,
                channelId: "c",
                messageId: "m-1",
              }),
          });
      },
    });
    mount(Host);

    const promise = api.act("increment", 1, (cur) => ({
      count: ((cur.count as number) ?? 0) + 1,
    }));
    // Optimistic flip lands on the right (channel, message) — proving the ids the
    // walker threaded reached the action.
    expect(extData(chat)).toEqual({ count: 4 });

    const data = await promise;
    expect(data).toEqual({ count: 10 });
    expect(extData(chat)).toEqual({ count: 10 });
    // The POST targeted the threaded channel + message id.
    expect(
      calls.some((c) => c.url.includes("/messages/m-1/nodes/ext-1/actions")),
    ).toBe(true);
  });

  it("the explicit three-arg form still works (back-compat)", async () => {
    const { fetch } = makeFetch([{ json: { data: { count: 7 } } }]);
    const { chat } = makeChat(fetch, { userId: "u-me" });
    seedCounter(chat, 1);

    let api!: ReturnType<typeof useExtensionAction>;
    const Child = defineComponent({
      setup() {
        api = useExtensionAction("c", "m-1", "ext-1");
        return () => h("div");
      },
    });
    mount(
      defineComponent({
        setup() {
          return () =>
            h(ChatProvider, { chat } as never, { default: () => h(Child) });
        },
      }),
    );

    const data = await api.act("increment", 1, (cur) => ({
      count: ((cur.count as number) ?? 0) + 1,
    }));
    expect(data).toEqual({ count: 7 });
    expect(extData(chat)).toEqual({ count: 7 });
  });
});
