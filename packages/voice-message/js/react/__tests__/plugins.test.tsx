import { afterEach, describe, expect, it } from "vitest";
import { cleanup, render } from "@testing-library/react";
import { ChatomChat, ChatomClient, FakeTransport } from "@axiomasoft/chatom";
import { ChatomContent, ChatomProvider } from "@axiomasoft/chatom/react";
import { voiceMessage, VoiceMessageRenderer } from "../index.js";

afterEach(cleanup);
describe("voiceMessage React factory", () => {
  it("registers and renders a node through the core walker", () => {
    const plugin = voiceMessage();
    expect(plugin.nodes).toEqual([
      { slug: "chatom.voice-message", version: 1 },
    ]);
    expect(plugin.renderers?.["chatom.voice-message"]).toBe(
      VoiceMessageRenderer,
    );
    const chat = new ChatomChat({
      client: new ChatomClient({ baseUrl: "https://test.invalid" }),
      transport: new FakeTransport(),
    });
    const view = render(
      <ChatomProvider chat={chat} plugins={[plugin]}>
        <ChatomContent
          document={{
            schemaVersion: 1,
            type: "doc",
            content: [
              {
                type: "extension",
                attrs: {
                  status: "ok",
                  reason: null,
                  ext: "chatom.voice-message",
                  instanceId: "node-1",
                  version: 1,
                  data: {
                    question: "Lunch?",
                    options: [{ id: "a", label: "Soup" }],
                    url: "https://test.invalid/image",
                  },
                  fallbackText: "preview",
                },
              },
            ],
          }}
        />
      </ChatomProvider>,
    );
    expect(
      view.container.querySelector(".chatom-extension--fallback"),
    ).toBeNull();
    expect(
      view.container.textContent || view.container.querySelector("img"),
    ).toBeTruthy();
    chat.disconnect();
  });
});
