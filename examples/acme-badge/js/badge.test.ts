import { describe, expect, it } from "vitest";
import { nodeFixtures, nodeVersionMatches, renderNode, type NodesManifest } from "@axiomasoft/chatom-testkit";
import { badge } from "./vue/index";
import manifest from "../resources/contracts/nodes.json";

describe("external badge renderer", () => {
  it("matches the PHP node version", () => {
    expect(nodeVersionMatches(badge(), manifest as NodesManifest)).toEqual([]);
  });
  it("renders v2 text and escapes markup", async () => {
    const { current } = nodeFixtures("acme.badge");
    current.attrs.version = 2;
    current.attrs.data = { title: "<script>Gold</script>" };
    const view = await renderNode(badge(), current, { framework: "vue" });
    try {
      expect(view.element.textContent).toContain("<script>Gold</script>");
      expect(view.element.querySelector("script")).toBeNull();
      expect(view.element.querySelector("[data-badge]")).not.toBeNull();
    } finally { view.unmount(); }
  });
  it("renders the fallback when the plugin is disabled", async () => {
    const { current } = nodeFixtures("acme.badge");
    current.attrs.version = 2;
    current.attrs.data = { title: "Gold" };
    const view = await renderNode({ id: "host.empty" }, current, { framework: "vue" });
    try {
      expect(view.element.textContent).toContain(current.attrs.fallbackText);
      expect(view.element.querySelector("[data-badge]")).toBeNull();
    } finally { view.unmount(); }
  });
  it("preserves opaque future nodes", async () => {
    const { future } = nodeFixtures("acme.badge");
    const view = await renderNode(badge(), future, { framework: "vue" });
    try {
      expect(view.element.textContent).toContain(future.attrs.fallbackText);
      expect(view.element.querySelector("[data-badge]")).toBeNull();
    } finally { view.unmount(); }
  });
});
