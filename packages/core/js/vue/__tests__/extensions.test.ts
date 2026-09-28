/**
 * Slice 5 tests — Vue extension nodes: the per-slug extension-renderer registry
 * (`provideExtensions`/`useExtensions`/`useExtensionState`), the two render-only
 * built-ins (`LinkCardRenderer`, `ImageRenderer`), and how the resolved
 * `extensions[]` companion overrides the node snapshot by `instanceId`.
 *
 * Asserts the contract end-to-end (reusing the Slice-2 harness: `ChatomContent`
 * + a `provide`-wrapping host + `mount`):
 *  - link-card renders title/description and a SAFE url;
 *  - an unsafe/absent `url`/`imageUrl` renders inert and does NOT throw;
 *  - image renders from the referenced attachment and degrades on a missing index;
 *  - `useExtensionState` returns resolved `extensions[]` data by instanceId and
 *    falls back to the node snapshot when absent;
 *  - an UNREGISTERED extension slug still renders `fallbackText`;
 *  - a `provideExtensions` override replaces a default renderer.
 */
import { describe, expect, it } from "vitest";
import { defineComponent, h, type Component } from "vue";
import { mount } from "@vue/test-utils";
import type {
  Attachment,
  ChatomDocument,
  MessageExtension,
} from "@axiomasoft/chatom";
import ChatomContent from "../content/ChatomContent.vue";
import LinkCardRenderer from "../content/LinkCardRenderer.vue";
import ImageRenderer from "../content/ImageRenderer.vue";
import {
  provideExtensions,
  useExtensionState,
  resolveExtensionData,
} from "../content/extensions.js";

/** A doc with one extension node at the top level. */
function extensionDoc(attrs: Record<string, unknown>): ChatomDocument {
  return {
    schemaVersion: 1,
    type: "doc",
    content: [{ type: "extension", attrs } as never],
  };
}

/** A link-card extension node carrying the given snapshot payload. */
function linkCardAttrs(
  data: Record<string, unknown>,
  fallbackText = "🔗 fallback",
): Record<string, unknown> {
  return {
    ext: "chatom.link-card",
    instanceId: "card-1",
    version: 1,
    data,
    fallbackText,
  };
}

/** An image extension node carrying the given snapshot payload. */
function imageAttrs(
  data: Record<string, unknown>,
  fallbackText = "🖼 fallback",
): Record<string, unknown> {
  return {
    ext: "chatom.image",
    instanceId: "img-1",
    version: 1,
    data,
    fallbackText,
  };
}

const IMAGE_ATTACHMENT: Attachment = {
  type: "image",
  url: "https://cdn.test/pic.png",
  size_bytes: 1024,
  name: "pic.png",
  meta: null,
};

describe("LinkCardRenderer (chatom.link-card)", () => {
  it("renders title, description and a SAFE url as an anchor card", () => {
    const doc = extensionDoc(
      linkCardAttrs({
        url: "https://example.com/article",
        title: "The headline",
        description: "A short summary.",
        imageUrl: "https://cdn.test/cover.png",
      }),
    );
    const wrapper = mount(ChatomContent, { props: { doc } });

    const card = wrapper.find("a.chatom-link-card");
    expect(card.exists()).toBe(true);
    expect(card.attributes("href")).toBe("https://example.com/article");
    expect(card.attributes("target")).toBe("_blank");
    expect(card.attributes("rel")).toBe("noopener noreferrer");
    expect(wrapper.find(".chatom-link-card__title").text()).toBe("The headline");
    expect(wrapper.find(".chatom-link-card__description").text()).toBe(
      "A short summary.",
    );
    // The cover image renders with the safe imageUrl.
    expect(wrapper.find("img.chatom-link-card__image").attributes("src")).toBe(
      "https://cdn.test/cover.png",
    );
  });

  it("trims the url before rendering it on the anchor", () => {
    const doc = extensionDoc(
      linkCardAttrs({ url: "  https://example.com/x  ", title: "T" }),
    );
    const wrapper = mount(ChatomContent, { props: { doc } });
    expect(wrapper.find("a.chatom-link-card").attributes("href")).toBe(
      "https://example.com/x",
    );
  });

  it("renders INERT (no anchor) for an unsafe url without throwing", () => {
    const doc = extensionDoc(
      linkCardAttrs({ url: "javascript:alert(1)", title: "Evil" }),
    );
    let wrapper!: ReturnType<typeof mount>;
    expect(() => {
      wrapper = mount(ChatomContent, { props: { doc } });
    }).not.toThrow();
    // No anchor, no executable href, but the card is not blank — title shows.
    expect(wrapper.find("a").exists()).toBe(false);
    expect(wrapper.find(".chatom-link-card--unsafe").exists()).toBe(true);
    expect(wrapper.find(".chatom-link-card__title").text()).toBe("Evil");
  });

  it("renders INERT for an ABSENT/non-string url and falls back to fallbackText", () => {
    const doc = extensionDoc(
      linkCardAttrs({ url: {} as never }, "🔗 cannot link"),
    );
    let wrapper!: ReturnType<typeof mount>;
    expect(() => {
      wrapper = mount(ChatomContent, { props: { doc } });
    }).not.toThrow();
    expect(wrapper.find("a").exists()).toBe(false);
    expect(wrapper.find(".chatom-link-card--unsafe").exists()).toBe(true);
    // No title → the fallbackText fills the title slot, never blank.
    expect(wrapper.find(".chatom-link-card__title").text()).toBe("🔗 cannot link");
  });

  it("omits an unsafe imageUrl but still renders the safe card", () => {
    const doc = extensionDoc(
      linkCardAttrs({
        url: "https://example.com",
        title: "Safe",
        imageUrl: "javascript:alert(1)",
      }),
    );
    const wrapper = mount(ChatomContent, { props: { doc } });
    expect(wrapper.find("a.chatom-link-card").exists()).toBe(true);
    // The unsafe image was dropped, not loaded.
    expect(wrapper.find("img.chatom-link-card__image").exists()).toBe(false);
  });

  it("does NOT use v-html — a script-looking title stays literal text", () => {
    const doc = extensionDoc(
      linkCardAttrs({ url: "https://example.com", title: "<script>x</script>" }),
    );
    const wrapper = mount(ChatomContent, { props: { doc } });
    expect(wrapper.find("script").exists()).toBe(false);
    expect(wrapper.find(".chatom-link-card__title").text()).toBe(
      "<script>x</script>",
    );
  });
});

describe("ImageRenderer (chatom.image)", () => {
  it("renders from the referenced attachment via attachmentIndex", () => {
    const doc = extensionDoc(imageAttrs({ attachmentIndex: 0, alt: "A picture" }));
    const wrapper = mount(ChatomContent, {
      props: { doc, attachments: [IMAGE_ATTACHMENT] },
    });

    const link = wrapper.find("a.chatom-image");
    expect(link.exists()).toBe(true);
    expect(link.attributes("href")).toBe("https://cdn.test/pic.png");
    expect(link.attributes("rel")).toBe("noopener noreferrer");
    const img = wrapper.find("img.chatom-image__img");
    expect(img.attributes("src")).toBe("https://cdn.test/pic.png");
    expect(img.attributes("alt")).toBe("A picture");
    expect(img.attributes("loading")).toBe("lazy");
  });

  it("degrades to fallbackText for an OUT-OF-RANGE attachmentIndex (no throw)", () => {
    const doc = extensionDoc(
      imageAttrs({ attachmentIndex: 5 }, "🖼 missing image"),
    );
    let wrapper!: ReturnType<typeof mount>;
    expect(() => {
      wrapper = mount(ChatomContent, {
        props: { doc, attachments: [IMAGE_ATTACHMENT] },
      });
    }).not.toThrow();
    expect(wrapper.find("img").exists()).toBe(false);
    expect(wrapper.find(".chatom-image--missing").text()).toBe("🖼 missing image");
  });

  it("degrades gracefully when there are NO attachments at all", () => {
    const doc = extensionDoc(imageAttrs({ attachmentIndex: 0 }, "🖼 none"));
    const wrapper = mount(ChatomContent, { props: { doc } });
    expect(wrapper.find("img").exists()).toBe(false);
    expect(wrapper.find(".chatom-image--missing").text()).toBe("🖼 none");
  });

  it("renders from a direct image url in data when present", () => {
    const doc = extensionDoc(
      imageAttrs({ url: "https://cdn.test/direct.png", alt: "Direct" }),
    );
    const wrapper = mount(ChatomContent, { props: { doc } });
    expect(wrapper.find("img.chatom-image__img").attributes("src")).toBe(
      "https://cdn.test/direct.png",
    );
  });

  it("does not link/load an unsafe attachment url", () => {
    const doc = extensionDoc(imageAttrs({ attachmentIndex: 0 }, "🖼 unsafe"));
    const unsafe: Attachment = { ...IMAGE_ATTACHMENT, url: "javascript:alert(1)" };
    const wrapper = mount(ChatomContent, {
      props: { doc, attachments: [unsafe] },
    });
    expect(wrapper.find("img").exists()).toBe(false);
    expect(wrapper.find(".chatom-image--missing").exists()).toBe(true);
  });
});

describe("extensions[] resolved state — override by instanceId", () => {
  it("resolveExtensionData merges resolved data OVER the node snapshot", () => {
    const extensions: MessageExtension[] = [
      {
        type: "chatom.link-card",
        version: 1,
        instanceId: "card-1",
        fallbackText: null,
        data: { url: "https://resolved.example/new", title: "Resolved title" },
      },
    ];
    const merged = resolveExtensionData(
      "card-1",
      { url: "https://snapshot.example/old", title: "Snap", description: "Keep me" },
      extensions,
    );
    // Resolved keys win; snapshot-only keys are kept.
    expect(merged.url).toBe("https://resolved.example/new");
    expect(merged.title).toBe("Resolved title");
    expect(merged.description).toBe("Keep me");
  });

  it("resolveExtensionData returns the snapshot when no entry matches", () => {
    const snapshot = { url: "https://snapshot.example", title: "Only snapshot" };
    expect(resolveExtensionData("card-1", snapshot, [])).toEqual(snapshot);
    expect(resolveExtensionData("card-1", snapshot, null)).toEqual(snapshot);
    expect(resolveExtensionData(undefined, snapshot, [])).toEqual(snapshot);
  });

  it("the walker hands an extension renderer the RESOLVED data (overrides snapshot)", () => {
    // Snapshot says one title; the resolved extensions[] entry overrides it.
    const doc = extensionDoc(
      linkCardAttrs({ url: "https://snapshot.example", title: "Snapshot title" }),
    );
    const extensions: MessageExtension[] = [
      {
        type: "chatom.link-card",
        version: 1,
        instanceId: "card-1",
        fallbackText: null,
        data: { url: "https://resolved.example", title: "Resolved title" },
      },
    ];
    const wrapper = mount(ChatomContent, { props: { doc, extensions } });
    expect(wrapper.find("a.chatom-link-card").attributes("href")).toBe(
      "https://resolved.example",
    );
    expect(wrapper.find(".chatom-link-card__title").text()).toBe("Resolved title");
  });

  it("falls back to the node snapshot when no resolved entry exists", () => {
    const doc = extensionDoc(
      linkCardAttrs({ url: "https://snapshot.example", title: "Snapshot title" }),
    );
    // extensions[] present but for a DIFFERENT instance.
    const extensions: MessageExtension[] = [
      {
        type: "chatom.link-card",
        version: 1,
        instanceId: "other",
        fallbackText: null,
        data: { url: "https://resolved.example", title: "Resolved" },
      },
    ];
    const wrapper = mount(ChatomContent, { props: { doc, extensions } });
    expect(wrapper.find("a.chatom-link-card").attributes("href")).toBe(
      "https://snapshot.example",
    );
    expect(wrapper.find(".chatom-link-card__title").text()).toBe("Snapshot title");
  });
});

describe("useExtensionState — resolved lookup by instanceId", () => {
  /** A probe component that renders the resolved data for an instanceId. */
  function probe(instanceId: string): Component {
    return defineComponent({
      setup() {
        const state = useExtensionState(instanceId);
        return () =>
          h("pre", { class: "probe" }, JSON.stringify(state.value ?? null));
      },
    });
  }

  it("returns the resolved extensions[] data for a matching instanceId", () => {
    const Probe = probe("card-1");
    const extensions: MessageExtension[] = [
      {
        type: "chatom.link-card",
        version: 1,
        instanceId: "card-1",
        fallbackText: null,
        data: { url: "https://resolved.example", title: "Resolved" },
      },
    ];
    // Mount the probe as an extension renderer so it lives under ChatomContent's
    // provided extension state.
    const Host = defineComponent({
      props: { extensions: { type: Array, required: true } },
      setup(props) {
        provideExtensions({ "chatom.link-card": Probe });
        return () =>
          h(ChatomContent, {
            doc: extensionDoc(linkCardAttrs({ url: "https://snapshot.example" })),
            extensions: props.extensions as never,
          });
      },
    });
    const wrapper = mount(Host, { props: { extensions } });
    const parsed = JSON.parse(wrapper.find(".probe").text());
    expect(parsed).toEqual({
      url: "https://resolved.example",
      title: "Resolved",
    });
  });

  it("returns undefined (caller falls back to snapshot) when no entry matches", () => {
    const Probe = probe("missing-id");
    const Host = defineComponent({
      setup() {
        provideExtensions({ "chatom.link-card": Probe });
        return () =>
          h(ChatomContent, {
            doc: extensionDoc(linkCardAttrs({ url: "https://snapshot.example" })),
            extensions: [],
          });
      },
    });
    const wrapper = mount(Host);
    expect(wrapper.find(".probe").text()).toBe("null");
  });
});

describe("default registration + fallback + overrides", () => {
  it("renders chatom.link-card via the DEFAULT renderer with no registration", () => {
    const doc = extensionDoc(
      linkCardAttrs({ url: "https://example.com", title: "Default-wired" }),
    );
    const wrapper = mount(ChatomContent, { props: { doc } });
    // The default LinkCardRenderer drew it; the base fallback did NOT.
    expect(wrapper.find(".chatom-link-card").exists()).toBe(true);
    expect(wrapper.find(".chatom-extension--fallback").exists()).toBe(false);
  });

  it("renders chatom.image via the DEFAULT renderer with no registration", () => {
    const doc = extensionDoc(imageAttrs({ attachmentIndex: 0 }));
    const wrapper = mount(ChatomContent, {
      props: { doc, attachments: [IMAGE_ATTACHMENT] },
    });
    expect(wrapper.find(".chatom-image").exists()).toBe(true);
    expect(wrapper.find(".chatom-extension--fallback").exists()).toBe(false);
  });

  it("an UNREGISTERED slug still falls through to ExtensionFallbackNode (fallbackText)", () => {
    const doc = extensionDoc({
      ext: "chatom.poll",
      instanceId: "poll-1",
      version: 1,
      data: { name: "Lunch?" },
      fallbackText: "📊 Poll: Lunch?",
    });
    const wrapper = mount(ChatomContent, { props: { doc } });
    const fallback = wrapper.find(".chatom-extension--fallback");
    expect(fallback.exists()).toBe(true);
    expect(fallback.text()).toBe("📊 Poll: Lunch?");
    expect(fallback.attributes("data-ext")).toBe("chatom.poll");
  });

  it("provideExtensions OVERRIDE replaces a default renderer", () => {
    const MyCard: Component = defineComponent({
      props: { node: { type: Object, required: true } },
      setup(props) {
        return () =>
          h(
            "div",
            { class: "my-card" },
            (props.node as { attrs: { data: { title: string } } }).attrs.data.title,
          );
      },
    });
    const Host = defineComponent({
      setup() {
        provideExtensions({ "chatom.link-card": MyCard });
        return () =>
          h(ChatomContent, {
            doc: extensionDoc(
              linkCardAttrs({ url: "https://example.com", title: "Custom" }),
            ),
          });
      },
    });
    const wrapper = mount(Host);
    // The consumer renderer drew it; the default LinkCardRenderer did NOT.
    expect(wrapper.find(".my-card").exists()).toBe(true);
    expect(wrapper.find(".my-card").text()).toBe("Custom");
    expect(wrapper.find(".chatom-link-card").exists()).toBe(false);
  });
});
