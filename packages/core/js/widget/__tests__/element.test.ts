/**
 * Smoke tests for the `<chatom-widget>` custom element (plan §5.2).
 *
 * happy-dom provides `customElements.define` + Shadow DOM, so we can assert the
 * element registers, upgrades into a shadow root, injects the bundled token
 * theme, and reflects attributes/`configure()` into its reactive config. The
 * full interaction (open → channel → send) is covered by the Playwright run on
 * the demo (the host-page isolation proof); here we pin the wiring contract.
 */
import { afterEach, describe, expect, it } from "vitest";
import { nextTick } from "vue";
import {
  ChatomWidgetElement,
  defineChatomWidget,
  hostConfig,
  mount,
  TAG_NAME,
} from "../element.js";
import { ChatomWidget } from "../index.js";

function flush(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, 0));
}

afterEach(() => {
  document.body.innerHTML = "";
});

describe("element registration", () => {
  it("registers <chatom-widget> on import (side effect)", () => {
    // Importing ../index.js (transitively, via ChatomWidget) defines the tag.
    expect(customElements.get(TAG_NAME)).toBe(ChatomWidgetElement);
  });

  it("defineChatomWidget is idempotent", () => {
    expect(() => {
      defineChatomWidget();
      defineChatomWidget();
    }).not.toThrow();
    expect(customElements.get(TAG_NAME)).toBe(ChatomWidgetElement);
  });

  it("exposes the public namespace on the default export", () => {
    expect(ChatomWidget.TAG_NAME).toBe(TAG_NAME);
    expect(typeof ChatomWidget.mount).toBe("function");
    expect(typeof ChatomWidget.define).toBe("function");
    expect(ChatomWidget.Element).toBe(ChatomWidgetElement);
  });
});

describe("config from attributes", () => {
  it("seeds the reactive config from attributes on connect", async () => {
    defineChatomWidget();
    const el = document.createElement(TAG_NAME) as ChatomWidgetElement;
    el.setAttribute("base-url", "https://api.test/api/v1/chatom");
    el.setAttribute("variant", "drawer");
    el.setAttribute("theme", "dark");
    el.setAttribute("actor-id", "u-7");
    document.body.appendChild(el);
    await flush();

    const config = el.getConfig();
    expect(config.baseUrl).toBe("https://api.test/api/v1/chatom");
    expect(config.variant).toBe("drawer");
    expect(config.theme).toBe("dark");
    expect(config.actorId).toBe("u-7");
  });

  it("reflects attribute changes into config live", async () => {
    defineChatomWidget();
    const el = document.createElement(TAG_NAME) as ChatomWidgetElement;
    el.setAttribute("base-url", "https://api.test/api/v1/chatom");
    document.body.appendChild(el);
    await flush();

    el.setAttribute("variant", "drawer");
    expect(el.getConfig().variant).toBe("drawer");
  });

  it("configure() merges JS-only config and returns the element", async () => {
    defineChatomWidget();
    const el = document.createElement(TAG_NAME) as ChatomWidgetElement;
    document.body.appendChild(el);
    await flush();

    const fetchStub =  () => Promise.resolve(new Response(null, { status: 204 }));
    const returned = el.configure({
      baseUrl: "https://api.test/api/v1/chatom",
      fetch: fetchStub,
      nameFor: () => "Ada",
    });

    expect(returned).toBe(el);
    expect(el.getConfig().baseUrl).toBe("https://api.test/api/v1/chatom");
    expect(typeof el.getConfig().fetch).toBe("function");
  });
});

describe("shadow DOM + style injection", () => {
  it("upgrades into a shadow root", async () => {
    defineChatomWidget();
    const el = document.createElement(TAG_NAME) as ChatomWidgetElement;
    el.setAttribute("base-url", "https://api.test/api/v1/chatom");
    document.body.appendChild(el);
    await flush();

    expect(el.shadowRoot).not.toBeNull();
  });

  it("injects the bundled stylesheets into the shadow root", async () => {
    defineChatomWidget();
    const el = document.createElement(TAG_NAME) as ChatomWidgetElement;
    el.setAttribute("base-url", "https://api.test/api/v1/chatom");
    document.body.appendChild(el);
    await flush();

    // Two `<style>` nodes — one per entry in `styles: [tokensCss, chatomCss]` —
    // are created INSIDE the shadow root, proving the bundled token theme is
    // injected in isolation (not on the host document). happy-dom creates the
    // nodes but does not populate their `textContent`, so the actual CSS-text
    // assertion (tokens + component classes present) lives in the Playwright run
    // against the demo; here we pin that the injection wiring fired.
    const styleNodes = el.shadowRoot?.querySelectorAll("style") ?? [];
    expect(styleNodes.length).toBeGreaterThanOrEqual(2);
    // The host document must NOT receive our component styles (leak check).
    const docStyles = [...document.querySelectorAll("style")]
      .map((s) => s.textContent)
      .join("\n");
    expect(docStyles).not.toContain("--chatom-slate-500");
  });
});

describe("programmatic mount + build", () => {
  it("mount(target, options) creates a configured element and builds a chat", async () => {
    const host = document.createElement("div");
    host.id = "host";
    document.body.appendChild(host);

    const mockFetch =  (url: string) => {

      if (url.endsWith("/channels")) {
        return Promise.resolve(new Response(
          JSON.stringify({
            data: [
              {
                locked_at: null,
                title: null,

                id: "c1",
                type: "direct",
                name: "Demo",
                frozen: false,
                member_count: 2,
                settings: null,
                extra_data: null,
                last_message_at: null,
                archived_at: null,
                created_at: "2026-06-30T00:00:00.000Z",
                updated_at: "2026-01-01T00:00:00Z",
              },
            ],
            links: { first: null, last: null, prev: null, next: null },
            meta: {
              path: "",
              per_page: 50,
              next_cursor: null,
              prev_cursor: null,
            },
          }),
          { status: 200, headers: { "Content-Type": "application/json" } },
        ));
      }
      return Promise.resolve(new Response(null, { status: 204 }));
    };

    let readyChat: unknown = null;
    host.addEventListener("chatom:chat-ready", (e) => {
      readyChat = (e as CustomEvent<{ chat: unknown }>).detail.chat;
    });

    const el = mount("#host", {
      baseUrl: "https://api.test/api/v1/chatom",
      actorId: "u-me",
      fetch: mockFetch,
    });
    await flush();
    await nextTick();

    expect(el.tagName.toLowerCase()).toBe(TAG_NAME);
    expect(hostConfig(el).baseUrl).toBe("https://api.test/api/v1/chatom");
    // The build path ran and announced a chat facade.
    expect(readyChat).not.toBeNull();
  });

  it("mount throws on a missing target", () => {
    expect(() => mount("#does-not-exist")).toThrow(/mount target not found/);
  });
});
