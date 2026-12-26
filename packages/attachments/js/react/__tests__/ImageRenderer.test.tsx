import { afterEach, expect, it } from "vitest";
import { cleanup, render } from "@testing-library/react";
import type { NodeProps } from "@axiomasoft/chatom/react";
import { ImageRenderer } from "../index.js";
afterEach(cleanup);
it("resolves attachments and rejects unsafe image URLs", () => {
  const node: NodeProps["node"] = {
    type: "extension",
    attrs: {
      status: "ok",
      reason: null,
      ext: "chatom.image",
      instanceId: "img",
      version: 1,
      data: { attachmentIndex: 0, alt: "<img>" },
      fallbackText: "image preview",
    },
  };
  const view = render(
    <ImageRenderer
      node={node}
      attachments={[
        {
          type: "image",
          url: "https://cdn.test/pic",
          name: "pic",
          size_bytes: 1,
          meta: null,
        },
      ]}
    />,
  );
  expect(view.container.querySelector("img")?.getAttribute("alt")).toBe(
    "<img>",
  );
  view.rerender(
    <ImageRenderer
      node={node}
      attachments={[
        {
          type: "image",
          url: "javascript:alert(1)",
          name: "pic",
          size_bytes: 1,
          meta: null,
        },
      ]}
    />,
  );
  expect(view.container.querySelector("img")).toBeNull();
  expect(view.container.textContent).toBe("image preview");
});

it("never renders an external data.url fallback without a resolved attachment", () => {
  const node: NodeProps["node"] = {
    type: "extension",
    attrs: {
      status: "ok",
      reason: null,
      ext: "chatom.image",
      instanceId: "img-smuggled",
      version: 1,
      data: { url: "https://evil.test/tracker.png", alt: "tracker" },
      fallbackText: "blocked image",
    },
  };
  const view = render(<ImageRenderer node={node} attachments={[]} />);
  expect(view.container.querySelector("img")).toBeNull();
  expect(view.container.querySelector("a")).toBeNull();
  expect(view.container.textContent).toBe("blocked image");
});
