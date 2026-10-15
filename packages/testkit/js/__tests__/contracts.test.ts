import { describe, expect, it } from "vitest";
import { defineComponent, h } from "vue";
import { createElement } from "react";
import type { ChatomPlugin } from "@axiomasoft/chatom";
import { attachments as vueAttachments } from "@axiomasoft/chatom-attachments/vue";
import { attachments as reactAttachments } from "@axiomasoft/chatom-attachments/react";
import { voiceMessage as vueVoice } from "@axiomasoft/chatom/voice-message/vue";
import { voiceMessage as reactVoice } from "@axiomasoft/chatom/voice-message/react";
import { poll as vuePoll } from "@axiomasoft/chatom/poll/vue";
import { poll as reactPoll } from "@axiomasoft/chatom/poll/react";
import { forum } from "@axiomasoft/chatom/forum/vue";
import imageManifest from "../../../core/modules/attachments/resources/contracts/nodes.json";
import voiceManifest from "../../../core/modules/voice-message/resources/contracts/nodes.json";
import pollManifest from "../../../core/modules/poll/resources/contracts/nodes.json";
import forumManifest from "../../../core/modules/forum/resources/contracts/nodes.json";
import { nodeFixtures, nodeVersionMatches, renderNode, type NodesManifest } from "../index.js";

const slug = "contract.badge";
const node = nodeFixtures(slug).current;
const declarations = { id: slug, nodes: [{ slug, version: 1 }] };
const manifest: NodesManifest = { schema: "chatom-nodes/v1", plugin: slug, nodes: [{ slug, version: 1, kind: "block", storage: "inline", interactive: false }] };

describe("PHP / JS node versions", () => {
  it("checks every first-party factory against its generated owner manifest", () => {
    for (const [plugin, owner] of [[vueAttachments(), imageManifest], [reactAttachments(), imageManifest], [vueVoice(), voiceManifest], [reactVoice(), voiceManifest], [vuePoll(), pollManifest], [reactPoll(), pollManifest], [forum(), forumManifest]] as const) {
      expect(nodeVersionMatches(plugin, owner as NodesManifest)).toEqual([]);
    }
  });
  it("detects wrong versions, missing nodes, duplicates and the wrong owner", () => {
    expect(nodeVersionMatches({ ...declarations, nodes: [{ slug, version: 2 }] }, manifest)).toEqual([`${slug}: js 2 ≠ php 1`]);
    expect(nodeVersionMatches({ ...declarations, nodes: [] }, manifest)).toEqual([`${slug}: js missing ≠ php 1`]);
    expect(nodeVersionMatches(declarations, { ...manifest, nodes: [] })).toEqual([`${slug}: js 1 ≠ php missing`]);
    expect(nodeVersionMatches({ ...declarations, nodes: [required(declarations.nodes[0]), required(declarations.nodes[0])] }, manifest)).toContain(`${slug}: duplicate js declaration`);
    expect(nodeVersionMatches({ ...declarations, id: "wrong.owner" }, manifest)).toContain("plugin: js wrong.owner ≠ php contract.badge");
  });
});

for (const framework of ["vue", "react"] as const) {
  const renderer = framework === "vue" ? defineComponent(() => () => h("strong", "badge")) : () => createElement("strong", null, "badge");
  const plugin: ChatomPlugin = { ...declarations, renderers: { [slug]: renderer } };
  describe(`${framework} renderNode`, () => {
    it("renders the registered plugin and releases its DOM", async () => {
      const view = await renderNode(plugin, node, { framework });
      expect(view.element.textContent).toBe("badge");
      expect(view.element.isConnected).toBe(true);
      view.unmount();
      view.unmount();
      expect(view.element.isConnected).toBe(false);
    });
    it("keeps fixtures independent and renders future / absent nodes as fallback", async () => {
      const fixtures = nodeFixtures(slug);
      fixtures.current.attrs.data.label = "changed";
      expect(nodeFixtures(slug).current.attrs.data).toEqual({});
      for (const fixture of [fixtures.future, fixtures.unknown]) {
        const view = await renderNode(plugin, fixture, { framework });
        expect(view.element.textContent).toBe(`[${slug}]`);
        view.unmount();
      }
      const again = await renderNode(plugin, node, { framework });
      expect(again.element.textContent).toBe("badge");
      again.unmount();
    });
  });
}

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
