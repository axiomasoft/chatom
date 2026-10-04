import { afterEach, describe, expect, it } from "vitest";
import { cleanup, render } from "@testing-library/react";
import type { MessageDocument } from "@axiomasoft/chatom";
import {
  ChatomContent,
  ChatomProvider,
  ChatomRegistryError,
  RendererRegistry,
  type ReactChatomPlugin,
} from "../index.js";

const First = () => <b>first</b>;
const Second = () => <b>second</b>;
const plugin: ReactChatomPlugin = {
  id: "acme.badge",
  renderers: { "acme.badge": First },
};
const document: MessageDocument = {
  schemaVersion: 1,
  type: "doc",
  content: [
    {
      type: "extension",
      attrs: {
        status: "ok",
        reason: null,
        ext: "acme.badge",
        instanceId: "badge-1",
        version: 1,
        data: {},
        fallbackText: "badge preview",
      },
    },
  ],
};
afterEach(cleanup);

describe("React plugins", () => {
  it("rejects duplicates and replaces only explicitly", () => {
    const registry = new RendererRegistry<typeof First>();
    registry.register("acme.badge", First);
    expect(() => { registry.register("acme.badge", Second); }).toThrow(
      ChatomRegistryError,
    );
    registry.register("acme.badge", Second, { replace: true });
    expect(registry.freeze()["acme.badge"]).toBe(Second);
  });
  it("keeps roots isolated and updates plugin props", () => {
    const first = render(
      <ChatomProvider plugins={[plugin]}>
        <ChatomContent document={document} />
      </ChatomProvider>,
    );
    const second = render(<ChatomContent document={document} />);
    expect(first.container.textContent).toBe("first");
    expect(second.container.textContent).toBe("badge preview");
    first.rerender(
      <ChatomProvider
        plugins={[{ ...plugin, renderers: { "acme.badge": Second } }]}
      >
        <ChatomContent document={document} />
      </ChatomProvider>,
    );
    expect(first.container.textContent).toBe("second");
  });
  it("rejects colliding plugin factories", () => {
    expect(() =>
      render(<ChatomProvider plugins={[plugin, plugin]}>body</ChatomProvider>),
    ).toThrow('Renderer already registered for "acme.badge"');
  });
  it("renders unknown state as fallback even with a renderer", () => {
    const view = render(
      <ChatomProvider plugins={[plugin]}>
        <ChatomContent
          document={document}
          nodes={[
            {
              reason: null,
              type: "acme.badge",
              instanceId: "badge-1",
              version: 2,
              status: "unknown",
              data: {},
              fallbackText: "future badge",
            },
          ]}
        />
      </ChatomProvider>,
    );
    expect(view.container.textContent).toBe("future badge");
    expect(
      view.container.querySelector('[data-node-type="extension"]'),
    ).not.toBeNull();
  });
});
