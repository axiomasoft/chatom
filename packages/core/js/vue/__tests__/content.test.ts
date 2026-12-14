/**
 * Tests — the JSON-document renderer (`ChatomContent`) + the node
 * registry + the back-compat MessageBody path.
 *
 * Asserts the document contract end-to-end: each base node renders; marks apply;
 * mention/link render with the right attrs and the mention emits; an UNKNOWN node
 * type renders the fallback (never blank, never throws); an `extension` node
 * renders its `fallbackText`; a consumer `provideNodes` override replaces a base
 * node; nested content (link inside paragraph, text inside link) renders.
 */
import { describe, expect, it } from "vitest";
import { defineComponent, h, type Component } from "vue";
import { mount } from "@vue/test-utils";
import type { MessageDocument } from "@axiomasoft/chatom";
import ChatomContent from "../content/ChatomContent.vue";
import { provideNodes } from "../content/registry.js";
import MessageBody from "../components/MessageBody.vue";
import { serverMessage } from "./helpers.js";

/** A doc with one paragraph wrapping the given inline nodes. */
function paragraphDoc(inline: unknown[]): MessageDocument {
  return {
    schemaVersion: 1,
    type: "doc",
    content: [{ type: "paragraph", content: inline as never }],
  };
}

describe("ChatomContent — base nodes", () => {
  it("renders text with bold/italic/code OBJECT marks (backend wire shape) via semantic classes", () => {
    // The marks are the OBJECT form `{ type: "bold" }` — exactly what the backend
    // `DocumentValidator` requires/persists (a bare-string mark is REJECTED
    // server-side). This is the fixture shape real server data carries.
    const doc = paragraphDoc([
      { type: "text", text: "plain " },
      { type: "text", text: "B", marks: [{ type: "bold" }] },
      { type: "text", text: "I", marks: [{ type: "italic" }] },
      { type: "text", text: "C", marks: [{ type: "code" }] },
    ]);
    const wrapper = mount(ChatomContent, { props: { doc } });

    expect(wrapper.find(".chatom-paragraph").exists()).toBe(true);
    expect(wrapper.text()).toContain("plain");
    expect(wrapper.find(".chatom-text--bold").text()).toBe("B");
    expect(wrapper.find(".chatom-text--italic").text()).toBe("I");
    expect(wrapper.find(".chatom-text--code").text()).toBe("C");
    // No v-html — a script-looking text run stays literal text.
    const scripted = mount(ChatomContent, {
      props: {
        doc: paragraphDoc([{ type: "text", text: "<script>x</script>" }]),
      },
    });
    expect(scripted.find("script").exists()).toBe(false);
    expect(scripted.text()).toContain("<script>x</script>");
  });

  it("defensively normalizes a malformed/hostile BARE-STRING mark to the same class", () => {
    // Canonical shape is the object, but malformed/hostile data may carry a bare
    // string. The renderer normalizes either form so it never breaks.
    const doc = paragraphDoc([
      { type: "text", text: "B", marks: ["bold"] },
      { type: "text", text: "I", marks: ["italic"] },
      { type: "text", text: "C", marks: ["code"] },
      // A malformed mark (no usable type) is ignored, text still renders.
      { type: "text", text: "X", marks: [{ foo: 1 }, null] },
    ]);
    const wrapper = mount(ChatomContent, { props: { doc } });

    expect(wrapper.find(".chatom-text--bold").text()).toBe("B");
    expect(wrapper.find(".chatom-text--italic").text()).toBe("I");
    expect(wrapper.find(".chatom-text--code").text()).toBe("C");
    expect(wrapper.text()).toContain("X");
  });

  it("renders a mention chip with the right attrs and emits mention-click", async () => {
    const doc = paragraphDoc([
      { type: "mention", attrs: { actorType: "bot", actorId: "u-7", label: "@Anna" } },
    ]);
    const wrapper = mount(ChatomContent, { props: { doc } });

    const chip = wrapper.find(".chatom-mention--link");
    expect(chip.exists()).toBe(true);
    expect(chip.text()).toBe("@Anna");

    await chip.trigger("click");
    expect(wrapper.emitted("mention-click")).toEqual([[{ type: "bot", id: "u-7" }]]);
  });

  it("emits the ActorRef of the mention: one id of two actor types is two mentions", async () => {
    const doc = paragraphDoc([
      { type: "mention", attrs: { actorType: "bot", actorId: "7", label: "@bot" } },
      { type: "mention", attrs: { actorType: "user", actorId: "7", label: "@user" } },
    ]);
    const wrapper = mount(ChatomContent, { props: { doc } });
    const chips = wrapper.findAll(".chatom-mention--link");

    await chips[0]?.trigger("click");
    await chips[1]?.trigger("click");

    expect(wrapper.emitted("mention-click")).toEqual([[{ type: "bot", id: "7" }], [{ type: "user", id: "7" }]]);
  });

  it("renders a node with no usable actor as a plain chip", async () => {
    const doc = paragraphDoc([
      { type: "mention", attrs: { actorType: "user", actorId: "u-3", label: "@Named" } },
      { type: "mention", attrs: { actorId: "9", label: "@NoType" } },
    ]);
    const wrapper = mount(ChatomContent, { props: { doc } });

    expect(wrapper.findAll(".chatom-mention--link")).toHaveLength(1);
    expect(wrapper.find(".chatom-mention:not(.chatom-mention--link)").text()).toBe("@NoType");
    await wrapper.find(".chatom-mention--link").trigger("click");
    expect(wrapper.emitted("mention-click")).toEqual([[{ type: "user", id: "u-3" }]]);
  });

  it("falls back to @actorId when a mention has no label", () => {
    const doc = paragraphDoc([{ type: "mention", attrs: { actorType: "user", actorId: "u-9" } }]);
    const wrapper = mount(ChatomContent, { props: { doc } });
    expect(wrapper.find(".chatom-mention--link").text()).toBe("@u-9");
  });

  it("falls back to @actorId for an EMPTY-STRING label (no invisible chip)", () => {
    // Matches the backend PlainTextRenderer: an empty label renders @actorId.
    const doc = paragraphDoc([
      { type: "mention", attrs: { actorType: "user", actorId: "u-9", label: "" } },
    ]);
    const wrapper = mount(ChatomContent, { props: { doc } });
    expect(wrapper.find(".chatom-mention--link").text()).toBe("@u-9");
  });

  it("stringifies an int actorId for display and the click emit", async () => {
    const doc = paragraphDoc([
      { type: "mention", attrs: { actorType: "user", actorId: 42 } },
    ]);
    const wrapper = mount(ChatomContent, { props: { doc } });
    const chip = wrapper.find(".chatom-mention--link");
    expect(chip.text()).toBe("@42");
    await chip.trigger("click");
    expect(wrapper.emitted("mention-click")).toEqual([[{ type: "user", id: "42" }]]);
  });

  it("renders an emoji (unicode, else :shortcode:)", () => {
    const unicode = mount(ChatomContent, {
      props: { doc: paragraphDoc([{ type: "emoji", attrs: { emoji: "🎉" } }]) },
    });
    expect(unicode.find(".chatom-emoji").text()).toBe("🎉");

    const shortcode = mount(ChatomContent, {
      props: {
        doc: paragraphDoc([{ type: "emoji", attrs: { shortcode: "tada" } }]),
      },
    });
    expect(shortcode.find(".chatom-emoji").text()).toBe(":tada:");
  });

  it("renders nothing for an emoji node with neither emoji nor shortcode", () => {
    const wrapper = mount(ChatomContent, {
      props: { doc: paragraphDoc([{ type: "emoji", attrs: {} }]) },
    });
    // No empty role="img" a11y dead-end.
    expect(wrapper.find(".chatom-emoji").exists()).toBe(false);
    expect(wrapper.find('[role="img"]').exists()).toBe(false);
  });

  it("coerces a non-string emoji attr — no `:[object Object]:` leak", () => {
    const wrapper = mount(ChatomContent, {
      props: {
        doc: paragraphDoc([
          { type: "emoji", attrs: { shortcode: {} } },
        ]),
      },
    });
    // The object did not leak into text; the node simply renders nothing.
    expect(wrapper.text()).not.toContain("[object Object]");
    expect(wrapper.find(".chatom-emoji").exists()).toBe(false);
  });
});

describe("ChatomContent — links + nesting", () => {
  it("renders an anchor with safe rel/target and walks nested text", () => {
    const doc = paragraphDoc([
      { type: "text", text: "see " },
      {
        type: "link",
        attrs: { href: "https://example.com" },
        content: [{ type: "text", text: "the docs" }],
      },
    ]);
    const wrapper = mount(ChatomContent, { props: { doc } });

    const a = wrapper.find("a.chatom-link");
    expect(a.exists()).toBe(true);
    expect(a.attributes("href")).toBe("https://example.com");
    expect(a.attributes("target")).toBe("_blank");
    expect(a.attributes("rel")).toBe("noopener noreferrer");
    // Nested text inside the link rendered.
    expect(a.text()).toBe("the docs");
  });

  it("guards a non-allowlisted href down to an inert span", () => {
    const doc = paragraphDoc([
      {
        type: "link",
        attrs: { href: "javascript:alert(1)" },
        content: [{ type: "text", text: "click" }],
      },
    ]);
    const wrapper = mount(ChatomContent, { props: { doc } });
    expect(wrapper.find("a").exists()).toBe(false);
    expect(wrapper.find("span.chatom-link--unsafe").text()).toBe("click");
  });

  it("renders the TRIMMED+validated href on the anchor, not the raw value", () => {
    const doc = paragraphDoc([
      {
        type: "link",
        attrs: { href: "  https://example.com/x  " },
        content: [{ type: "text", text: "x" }],
      },
    ]);
    const wrapper = mount(ChatomContent, { props: { doc } });
    expect(wrapper.find("a.chatom-link").attributes("href")).toBe(
      "https://example.com/x",
    );
  });

  it("renders an inert span (no throw, no blanked siblings) for a NON-STRING href", () => {
    const doc = paragraphDoc([
      { type: "text", text: "before " },
      {
        type: "link",
        attrs: { href: {} },
        content: [{ type: "text", text: "click" }],
      },
      { type: "text", text: " after" },
    ] as never);
    // Must not throw a TypeError on `props.href.trim()`.
    const wrapper = mount(ChatomContent, { props: { doc } });
    // Siblings survived — the whole message did not blank.
    expect(wrapper.text()).toContain("before");
    expect(wrapper.text()).toContain("after");
    expect(wrapper.find("a").exists()).toBe(false);
    expect(wrapper.find("span.chatom-link--unsafe").text()).toBe("click");
  });

  it("renders an inert span for an ABSENT href without throwing", () => {
    const doc = paragraphDoc([
      { type: "text", text: "keep" },
      { type: "link", attrs: {}, content: [{ type: "text", text: "c" }] },
    ] as never);
    const wrapper = mount(ChatomContent, { props: { doc } });
    expect(wrapper.text()).toContain("keep");
    expect(wrapper.find("a").exists()).toBe(false);
    expect(wrapper.find("span.chatom-link--unsafe").exists()).toBe(true);
  });
});

describe("ChatomContent — fallback path", () => {
  it("renders an unknown node type via unknownNode without throwing or blanking", () => {
    const doc: MessageDocument = {
      schemaVersion: 99,
      type: "doc",
      content: [
        { type: "paragraph", content: [{ type: "text", text: "before" }] },
        // A node type this client version does not model.
        {
          type: "future-callout",
          attrs: { fallbackText: "A callout" },
        },
      ],
    };
    const wrapper = mount(ChatomContent, { props: { doc } });

    expect(wrapper.text()).toContain("before");
    const unknown = wrapper.find(".chatom-unknown");
    expect(unknown.exists()).toBe(true);
    // It rendered the node's fallbackText, not a blank.
    expect(unknown.text()).toBe("A callout");
    expect(unknown.attributes("data-node-type")).toBe("future-callout");
  });

  it("renders an unknown node with no fallbackText as a neutral placeholder", () => {
    const doc: MessageDocument = {
      schemaVersion: 99,
      type: "doc",
      content: [{ type: "mystery" }],
    };
    const wrapper = mount(ChatomContent, { props: { doc } });
    const ph = wrapper.find(".chatom-unknown--placeholder");
    expect(ph.exists()).toBe(true);
    expect(ph.text()).toBe("[mystery]");
  });

  it("renders an extension node's fallbackText via the base extension renderer", () => {
    const doc = paragraphDoc([
      {
        type: "extension",
        attrs: {
          status: "ok",
          reason: null,

          ext: "chatom.poll",
          instanceId: "x-1",
          version: 1,
          data: { name: "Lunch?" },
          fallbackText: "Poll: Lunch?",
        },
      },
    ]);
    const wrapper = mount(ChatomContent, { props: { doc } });
    const ext = wrapper.find(".chatom-extension--fallback");
    expect(ext.exists()).toBe(true);
    expect(ext.text()).toBe("Poll: Lunch?");
    expect(ext.attributes("data-ext")).toBe("chatom.poll");
  });

  it("does not leak [object Object] for a non-string extension fallbackText", () => {
    const doc = paragraphDoc([
      {
        type: "extension",
        attrs: {
          status: "ok",
          reason: null,
          ext: "chatom.poll",
          instanceId: "x",
          version: 1,
          data: {},
          fallbackText: {},
        },
      },
    ]);
    const wrapper = mount(ChatomContent, { props: { doc } });
    expect(wrapper.text()).not.toContain("[object Object]");
  });

  it("renders nothing for a null/empty doc", () => {
    const empty = mount(ChatomContent, { props: { doc: null } });
    expect(empty.text()).toBe("");
    const noContent = mount(ChatomContent, {
      props: { doc: { schemaVersion: 1, type: "doc", content: [] } },
    });
    expect(noContent.text()).toBe("");
  });

  it("bounds recursion: a document nested past the cap renders a placeholder, never throws", () => {
    // Build a pathologically deep tree (500 nested links) — far past the depth
    // cap (64) and the level that would overflow a naive recursive walk.
    const DEPTH = 500;
    let inner: Record<string, unknown> = { type: "text", text: "leaf" };
    for (let i = 0; i < DEPTH; i++) {
      inner = {
        type: "link",
        attrs: { href: "https://example.com" },
        content: [inner],
      };
    }
    const doc: MessageDocument = {
      schemaVersion: 1,
      type: "doc",
      content: [{ type: "paragraph", content: [inner] } as never],
    };

    // The whole render must not throw a RangeError / blank the body.
    let wrapper!: ReturnType<typeof mount>;
    expect(() => {
      wrapper = mount(ChatomContent, { props: { doc } });
    }).not.toThrow();

    // The walk descended to the cap, then handed the over-deep `link` node to
    // the unknownNode fallback WITHOUT recursing into its children — so the
    // deepest leaf text never rendered (recursion truly stopped).
    const capped = wrapper.find('.chatom-unknown[data-node-type="link"]');
    expect(capped.exists()).toBe(true);
    expect(wrapper.text()).not.toContain("leaf");
    // The outer paragraph still rendered (siblings/ancestors not blanked).
    expect(wrapper.find(".chatom-paragraph").exists()).toBe(true);
  });
});

describe("provideNodes — consumer overrides", () => {
  it("replaces a base node renderer for the whole subtree", () => {
    const MyText: Component = defineComponent({
      props: { text: String, marks: Array },
      setup(props) {
        return () => h("span", { class: "my-text" }, `«${String(props.text)}»`);
      },
    });

    const Host = defineComponent({
      props: { doc: { type: Object, required: true } },
      setup(props) {
        provideNodes({ text: MyText });
        return () => h(ChatomContent, { doc: props.doc as never });
      },
    });

    const doc = paragraphDoc([{ type: "text", text: "hi" }]);
    const wrapper = mount(Host, { props: { doc } });

    expect(wrapper.find(".my-text").exists()).toBe(true);
    expect(wrapper.find(".my-text").text()).toBe("«hi»");
    // The base text wrapper class is not used for a plain (unmarked) run anyway,
    // but the override clearly took over the render.
    expect(wrapper.text()).toContain("«hi»");
  });

  it("lets a consumer register a per-slug extension renderer over the fallback", () => {
    const PollRenderer: Component = defineComponent({
      props: { node: { type: Object, required: true } },
      setup(props) {
        return () =>
          h(
            "div",
            { class: "my-poll" },
            (props.node as { attrs: { data: { name: string } } }).attrs.data
              .name,
          );
      },
    });

    const Host = defineComponent({
      props: { doc: { type: Object, required: true } },
      setup(props) {
        provideNodes({ "chatom.poll": PollRenderer });
        return () => h(ChatomContent, { doc: props.doc as never });
      },
    });

    const doc = paragraphDoc([
      {
        type: "extension",
        attrs: {
          status: "ok",
          reason: null,

          ext: "chatom.poll",
          instanceId: "x-1",
          version: 1,
          data: { name: "Lunch?" },
          fallbackText: "Poll: Lunch?",
        },
      },
    ]);
    const wrapper = mount(Host, { props: { doc } });

    // The per-slug renderer drew it; the fallback did NOT.
    expect(wrapper.find(".my-poll").exists()).toBe(true);
    expect(wrapper.find(".my-poll").text()).toBe("Lunch?");
    expect(wrapper.find(".chatom-extension--fallback").exists()).toBe(false);
  });
});

describe("MessageBody — document vs plaintext back-compat", () => {
  it("renders message.content through ChatomContent when present", () => {
    const message = serverMessage({
      id: "m1",
      body: "hello world", // derived plaintext, ignored when content is present
      content: paragraphDoc([
        { type: "text", text: "hello " },
        { type: "text", text: "world", marks: [{ type: "bold" }] },
      ]),
    });
    const wrapper = mount(MessageBody, { props: { message } });

    expect(wrapper.find(".chatom-content").exists()).toBe(true);
    expect(wrapper.find(".chatom-text--bold").text()).toBe("world");
    expect(wrapper.text()).toContain("hello");
  });

  it("falls back to plaintext mention segments when content is absent", async () => {
    const message = serverMessage({
      id: "m1",
      body: "ping @anna",
      content: null,
    });
    const wrapper = mount(MessageBody, {
      props: {
        message,
        resolveMention: { actorFor: () => ({ type: "user", id: "u-anna" }), nameFor: () => "Anna" },
      },
    });

    // No document path.
    expect(wrapper.find(".chatom-content").exists()).toBe(false);
    const chip = wrapper.find(".chatom-mention--link");
    expect(chip.exists()).toBe(true);
    expect(chip.text()).toBe("@Anna");

    await chip.trigger("click");
    expect(wrapper.emitted("mention-click")).toEqual([[{ type: "user", id: "u-anna" }]]);
  });

  it("renders the deleted placeholder regardless of content", () => {
    const message = serverMessage({
      id: "m1",
      type: "deleted",
      body: null,
      content: null,
    });
    const wrapper = mount(MessageBody, { props: { message } });
    expect(wrapper.find(".chatom-message__deleted").exists()).toBe(true);
    expect(wrapper.find(".chatom-content").exists()).toBe(false);
    expect(wrapper.find(".chatom-message__body").exists()).toBe(false);
  });

  it("forwards mention-click from a document mention node", async () => {
    const message = serverMessage({
      id: "m1",
      body: "@Anna",
      content: paragraphDoc([
        { type: "mention", attrs: { actorType: "user", actorId: "u-anna", label: "@Anna" } },
      ]),
    });
    const wrapper = mount(MessageBody, { props: { message } });

    await wrapper.find(".chatom-mention--link").trigger("click");
    expect(wrapper.emitted("mention-click")).toEqual([[{ type: "user", id: "u-anna" }]]);
  });
});
