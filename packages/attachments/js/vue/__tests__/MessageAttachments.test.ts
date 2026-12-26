import { describe, expect, it } from "vitest";
import { mount } from "@vue/test-utils";
import type { FileReference } from "@axiomasoft/chatom";
import MessageAttachments from "../MessageAttachments.vue";

const image: FileReference = { type: "image", url: "https://cdn/x.png", size_bytes: 2048, name: "x.png", meta: null };
const document: FileReference = { type: "document", url: "https://cdn/y.pdf", size_bytes: 1048576, name: "y.pdf", meta: null };

describe("MessageAttachments", () => {
  it("renders an image thumbnail and a file chip", () => {
    const wrapper = mount(MessageAttachments, { props: { files: [image, document] } });

    const img = wrapper.find(".chatom-attachment--image img");
    expect(img.exists()).toBe(true);
    expect(img.attributes("src")).toBe("https://cdn/x.png");
    expect(img.attributes("loading")).toBe("lazy");

    const file = wrapper.find(".chatom-attachment--file");
    expect(file.exists()).toBe(true);
    expect(file.text()).toContain("y.pdf");
    expect(file.text()).toContain("1.0 MB");
  });

  it("renders nothing without files", () => {
    const wrapper = mount(MessageAttachments, { props: { files: [] } });
    expect(wrapper.find(".chatom-attachments").exists()).toBe(false);
  });

  it("renders every kind of chip: icons, sizes and a missing name", () => {
    const files: FileReference[] = [
      { type: "voice", url: "https://cdn/v/clip.ogg", size_bytes: 10, name: null, meta: null },
      { type: "video", url: "https://cdn/m.mp4", size_bytes: 5 * 1024 * 1024 * 1024, name: "m.mp4", meta: null },
      { type: "document", url: "https://cdn/n.txt", size_bytes: 20 * 1024, name: "n.txt", meta: null },
    ];
    const wrapper = mount(MessageAttachments, { props: { files } });
    const chips = wrapper.findAll(".chatom-attachment--file");
    expect(chips).toHaveLength(3);
    expect(chips[0]?.text()).toContain("🎙");
    expect(chips[0]?.text()).toContain("clip.ogg");
    expect(chips[0]?.text()).toContain("10 B");
    expect(chips[1]?.text()).toContain("🎬");
    expect(chips[1]?.text()).toContain("5.0 GB");
    expect(chips[2]?.text()).toContain("📄");
    expect(chips[2]?.text()).toContain("20 KB");
  });

  it("renders INERT (no anchor/img) for an UNSAFE attachment url", () => {
    const files: FileReference[] = [
      { type: "document", url: "javascript:alert(1)", size_bytes: 10, name: "evil", meta: null },
      { type: "image", url: "data:text/html,<script>x</script>", size_bytes: 10, name: "x", meta: null },
      { type: "image", url: "/\\evil.com/a.png", size_bytes: 10, name: "bs1", meta: null },
      { type: "image", url: "/\\/evil.com/b.png", size_bytes: 10, name: "bs2", meta: null },
      { type: "image", url: "\\evil.com/c.png", size_bytes: 10, name: "bs3", meta: null },
      { type: "document", url: "https://good.test\\@evil.test/d.pdf", size_bytes: 10, name: "bs4", meta: null },
    ];
    const wrapper = mount(MessageAttachments, { props: { files } });

    expect(wrapper.find("a").exists()).toBe(false);
    expect(wrapper.find("img").exists()).toBe(false);
    expect(wrapper.findAll(".chatom-attachment--unsafe")).toHaveLength(6);
    expect(wrapper.text()).toContain("evil");
    expect(wrapper.text()).toContain("x");
  });
});
