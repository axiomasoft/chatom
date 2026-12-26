import { describe, expect, it } from "vitest";
import { mount } from "@vue/test-utils";
import type { Attachment, MessageDocument } from "@axiomasoft/chatom";
import { ChatomContent, createChatom } from "@axiomasoft/chatom/vue";
import { attachments } from "../index.js";

function extensionDoc(attrs: Record<string, unknown>): MessageDocument {
  return { schemaVersion: 1, type: "doc", content: [{ type: "extension", attrs }] };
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

describe("ImageRenderer (chatom.image)", () => {
  it("renders from the referenced attachment via attachmentIndex", () => {
    const doc = extensionDoc(imageAttrs({ attachmentIndex: 0, alt: "A picture" }));
    const wrapper = mount(ChatomContent, {
      global: { plugins: [createChatom({ plugins: [attachments()] })] },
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
        global: { plugins: [createChatom({ plugins: [attachments()] })] },
      props: { doc, attachments: [IMAGE_ATTACHMENT] },
      });
    }).not.toThrow();
    expect(wrapper.find("img").exists()).toBe(false);
    expect(wrapper.find(".chatom-image--missing").text()).toBe("🖼 missing image");
  });

  it("degrades gracefully when there are NO attachments at all", () => {
    const doc = extensionDoc(imageAttrs({ attachmentIndex: 0 }, "🖼 none"));
    const wrapper = mount(ChatomContent, { global: { plugins: [createChatom({ plugins: [attachments()] })] },
      props: { doc } });
    expect(wrapper.find("img").exists()).toBe(false);
    expect(wrapper.find(".chatom-image--missing").text()).toBe("🖼 none");
  });

  it("never renders an external data.url fallback without a resolved attachment", () => {
    const doc = extensionDoc(
      imageAttrs(
        { url: "https://evil.test/tracker.png", alt: "Tracker" },
        "🖼 blocked",
      ),
    );
    const wrapper = mount(ChatomContent, {
      global: { plugins: [createChatom({ plugins: [attachments()] })] },
      props: { doc },
    });
    expect(wrapper.find("img").exists()).toBe(false);
    expect(wrapper.find("a.chatom-image").exists()).toBe(false);
    expect(wrapper.find(".chatom-image--missing").text()).toBe("🖼 blocked");
  });

  it("does not link/load an unsafe attachment url", () => {
    const doc = extensionDoc(imageAttrs({ attachmentIndex: 0 }, "🖼 unsafe"));
    const unsafe: Attachment = { ...IMAGE_ATTACHMENT, url: "javascript:alert(1)" };
    const wrapper = mount(ChatomContent, {
      global: { plugins: [createChatom({ plugins: [attachments()] })] },
      props: { doc, attachments: [unsafe] },
    });
    expect(wrapper.find("img").exists()).toBe(false);
    expect(wrapper.find(".chatom-image--missing").exists()).toBe(true);
  });
});
