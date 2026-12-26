/**
 * Smoke tests for the `<chatom-widget>` custom element (plan §5.2).
 *
 * happy-dom provides `customElements.define` + Shadow DOM, so we can assert the
 * element registers, upgrades into a shadow root, injects the bundled token
 * theme, and reflects attributes/`configure()` into its reactive config. The
 * full interaction (open → channel → send) is covered by the Playwright run on
 * the demo (the host-page isolation proof); here we pin the wiring contract.
 */
import { afterEach, describe, expect, it, vi } from "vitest";
import { defineComponent, defineCustomElement, h, nextTick, toRaw, type Component } from "vue";
import {
  ChatomWidgetElement,
  defineChatomWidget,
  hostConfig,
  mount,
  TAG_NAME,
} from "../element.js";
import { ChatomWidget } from "../index.js";
import WidgetRoot from "../WidgetRoot.vue";
import type { ChatomChat, ChatomPlugin } from "@axiomasoft/chatom";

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
    el.setAttribute("tenant", "acme");
    document.body.appendChild(el);
    await flush();

    const config = el.getConfig();
    expect(config.baseUrl).toBe("https://api.test/api/v1/chatom");
    expect(config.variant).toBe("drawer");
    expect(config.theme).toBe("dark");
    expect(config.actorId).toBe("u-7");
    expect(config.tenant).toBe("acme");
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

describe("public configure helper", () => {
  it("configures upgraded elements by reference or selector and returns null for absent selectors", () => {
    const el = document.createElement(TAG_NAME) as ChatomWidgetElement;
    el.id = "configured-widget";
    document.body.appendChild(el);
    expect(ChatomWidget.configure(el, { title: "Inbox" })).toBe(el);
    expect(ChatomWidget.configure("#configured-widget", { theme: "dark" })).toBe(el);
    expect(el.getConfig().title).toBe("Inbox");
    expect(el.getConfig().theme).toBe("dark");
    expect(ChatomWidget.configure("#missing", { title: "Unused" })).toBeNull();
  });

  it("stages config before an element is upgraded", () => {
    const element = document.createElement("div");
    expect(ChatomWidget.configure(element, { title: "Staged", actorId: "alice" })).toBe(element);
    expect(hostConfig(element)).toMatchObject({ title: "Staged", actorId: "alice" });
  });
});

describe("widget root interaction events", () => {
  it("forwards opening and channel selection events from the shadow widget", async () => {
    const fetchStub = (url: string) => Promise.resolve(new Response(JSON.stringify(
      url.endsWith("/channels") ? {
        data: [{ revision: 1, id: "c1", type: "group", name: "Support", title: null, locked_at: null, frozen: false, member_count: 1, settings: null, extra_data: null, last_message_at: null, archived_at: null, created_at: "2026-01-01T00:00:00Z", updated_at: "2026-01-01T00:00:00Z" }],
        links: { first: null, last: null, prev: null, next: null },
        meta: { path: "", per_page: 50, next_cursor: null, prev_cursor: null },
      } : { data: [], links: { first: null, last: null, prev: null, next: null }, meta: { next_cursor: null } },
    ), { status: 200, headers: { "Content-Type": "application/json" } }));
    const host = document.createElement("div");
    document.body.appendChild(host);
    const el = mount(host, { baseUrl: "https://api.test/api/v1/chatom", fetch: fetchStub });
    const toggles: unknown[] = [];
    const channels: unknown[] = [];
    el.addEventListener("toggle", (event: Event) => { toggles.push((event as CustomEvent<unknown>).detail); });
    el.addEventListener("open-channel", (event) => { channels.push((event as CustomEvent<unknown>).detail); });
    await flush(); await nextTick();
    const launcher = el.shadowRoot?.querySelector<HTMLButtonElement>(".chatom-launcher");
    expect(launcher).not.toBeNull();
    launcher?.click();
    await flush(); await nextTick();
    expect(toggles).toEqual([[true]]);
    const channel = el.shadowRoot?.querySelector<HTMLButtonElement>(".chatom-channel-list__button");
    expect(channel?.textContent).toContain("Support");
    channel?.click();
    await flush(); await nextTick();
    expect(channels).toEqual([["c1"]]);
    launcher?.click();
    await flush(); await nextTick();
    expect(toggles).toEqual([[true], [false]]);
  });
});

describe("Echo transport configuration", () => {
  it("rejects an Echo instance without leaveChannel through Vue's error boundary", async () => {
    const errors: { error: unknown; info: string }[] = [];
    const warnings: string[] = [];
    const Element = defineCustomElement(WidgetRoot, {
      configureApp(app) {
        app.config.errorHandler = (error, _instance, info) => { errors.push({ error, info }); };
        app.config.warnHandler = (message) => { warnings.push(message); };
      },
    });
    customElements.define("chatom-widget-invalid-echo-test", Element);
    const el = new Element();
    const privateChannel = vi.fn(() => ({ listen: vi.fn() }));
    const ready = vi.fn();
    el.addEventListener("chatom:chat-ready", ready);
    Object.assign(hostConfig(el), {
      baseUrl: "https://api.test/api/v1/chatom",
      actorId: "me",
      echo: { private: privateChannel },
    });
    document.body.appendChild(el);
    await flush(); await nextTick();
    expect(errors).toHaveLength(1);
    expect(errors[0]?.error).toBeInstanceOf(TypeError);
    expect(errors[0]?.error).toMatchObject({ message: "[@axiomasoft/chatom/widget] Invalid Echo instance" });
    expect(errors[0]?.info).toBe("watcher callback");
    expect(warnings).toEqual([]);
    expect(privateChannel).not.toHaveBeenCalled();
    expect(ready).not.toHaveBeenCalled();
    el.remove(); await nextTick();
  });

  it("builds a valid Echo transport, subscribes a channel, and disconnects on removal", async () => {
    const echo = { private: vi.fn(() => ({ listen: vi.fn() })), leaveChannel: vi.fn(), disconnect: vi.fn() };
    const host = document.createElement("div");
    document.body.appendChild(host);
    let chat: ChatomChat | undefined;
    host.addEventListener("chatom:chat-ready", (event) => {
      chat = (event as CustomEvent<{ chat: ChatomChat }>).detail.chat;
    });
    const el = mount(host, { baseUrl: "https://api.test/api/v1/chatom", actorId: "me", echo });
    await flush(); await nextTick();
    expect(chat?.transport.state()).toBe("open");
    chat?.transport.subscribe("chatom.channel.c", () => undefined);
    expect(echo.private).toHaveBeenCalledWith("chatom.channel.c");
    el.remove(); await flush(); await nextTick();
    expect(echo.leaveChannel).toHaveBeenCalledWith("private-chatom.channel.c");
    expect(echo.disconnect).toHaveBeenCalledOnce();
    expect(chat?.transport.state()).toBe("closed");
  });
});

describe("module plugins", () => {
  const renderer = defineComponent({ setup: () => () => h("span") });
  const plugin = (id: string, slug: string): ChatomPlugin<Component> => ({ id, renderers: { [slug]: renderer } });

  async function mountWith(tag: string, plugins: readonly ChatomPlugin<Component>[]) {
    const errors: unknown[] = [];
    const Element = defineCustomElement(WidgetRoot, { configureApp(app) { app.config.errorHandler = (error) => { errors.push(error); }; } });
    customElements.define(tag, Element);
    const el = new Element();
    Object.assign(hostConfig(el), { baseUrl: "https://api.test/api/v1/chatom", actorId: "me", plugins });
    document.body.appendChild(el);
    await flush(); await nextTick();
    el.remove(); await nextTick();
    return errors;
  }

  it("stores the explicit list through configure() and imports no module by default", () => {
    const el = document.createElement(TAG_NAME) as ChatomWidgetElement;
    expect(el.getConfig().plugins).toBeUndefined();
    const list = [plugin("chatom.attachments", "chatom.attachments.files")];
    el.configure({ plugins: list });
    expect(toRaw(el.getConfig().plugins)).toBe(list);
  });

  it("registers the renderers of every listed plugin", async () => {
    expect(await mountWith("chatom-widget-plugins-test", [plugin("a", "a.node"), plugin("b", "chatom.attachments.input"), { id: "c" }])).toEqual([]);
  });

  it("rejects two plugins registering the same renderer", async () => {
    const errors = await mountWith("chatom-widget-duplicate-plugins-test", [plugin("a", "same.node"), plugin("b", "same.node")]);
    expect(errors).toHaveLength(1);
    expect(errors[0]).toMatchObject({ name: "ChatomRegistryError" });
  });

  it("clears config keys when observed HTML attributes are removed", () => {
    const el = document.createElement(TAG_NAME) as ChatomWidgetElement;
    el.setAttribute("space", "support");
    el.setAttribute("theme", "dark");
    expect(el.getConfig().space).toBe("support");
    expect(el.getConfig().theme).toBe("dark");

    el.removeAttribute("space");
    el.removeAttribute("theme");
    expect(el.getConfig().space).toBeUndefined();
    expect(el.getConfig().theme).toBeUndefined();
  });

  it("remounts ChatomWidget on authToken changes without leaking authToken or headers into VNode keys", async () => {
    const host = document.createElement("div");
    document.body.appendChild(host);
    const chats: ChatomChat[] = [];
    host.addEventListener("chatom:chat-ready", (event) => {
      chats.push((event as CustomEvent<{ chat: ChatomChat }>).detail.chat);
    });

    const el = mount(host, {
      baseUrl: "https://api.test/api/v1/chatom",
      actorId: "me",
      authToken: "super-secret-token-alpha",
      headers: { "X-Secret-Header": "super-secret-header-value" },
    });
    await flush();
    await nextTick();

    const firstRoot = el.shadowRoot?.querySelector(".chatom");
    expect(firstRoot).not.toBeNull();
    expect(chats).toHaveLength(1);

    const collectVNodeKeys = (): unknown[] => {
      const keys: unknown[] = [];
      const visited = new Set<unknown>();
      const walk = (vnode: unknown): void => {
        if (typeof vnode !== "object" || vnode === null || visited.has(vnode)) return;
        visited.add(vnode);
        const node = vnode as {
          key?: unknown;
          children?: unknown;
          component?: { subTree?: unknown } | null;
        };
        if (node.key !== undefined && node.key !== null) {
          keys.push(node.key);
        }
        if (Array.isArray(node.children)) {
          for (const child of node.children) walk(child);
        }
        if (node.component?.subTree !== undefined) {
          walk(node.component.subTree);
        }
      };
      const instance = (el as unknown as {
        _instance?: { subTree?: unknown };
      })._instance;
      walk(instance?.subTree);
      return keys;
    };

    const keysBefore = collectVNodeKeys();
    expect(keysBefore).toContain(1);
    expect(JSON.stringify(keysBefore)).not.toContain("super-secret-token-alpha");
    expect(JSON.stringify(keysBefore)).not.toContain("super-secret-header-value");
    expect(el.shadowRoot?.innerHTML ?? "").not.toContain("super-secret-token-alpha");
    expect(el.shadowRoot?.innerHTML ?? "").not.toContain("super-secret-header-value");

    el.configure({ authToken: "super-secret-token-beta" });
    await flush();
    await nextTick();

    const secondRoot = el.shadowRoot?.querySelector(".chatom");
    expect(secondRoot).not.toBeNull();
    expect(secondRoot).not.toBe(firstRoot);
    expect(chats).toHaveLength(2);
    expect(chats[1]).not.toBe(chats[0]);

    const keysAfter = collectVNodeKeys();
    expect(keysAfter).toContain(2);
    expect(JSON.stringify(keysAfter)).not.toContain("super-secret-token-beta");
    expect(JSON.stringify(keysAfter)).not.toContain("super-secret-header-value");
    expect(el.shadowRoot?.innerHTML ?? "").not.toContain("super-secret-token-beta");

    el.remove();
    await nextTick();
  });

  it("supports actor-type attribute and configure({ actorType }) for non-user acting actors", async () => {
    const echo = { private: vi.fn(() => ({ listen: vi.fn() })), leaveChannel: vi.fn(), disconnect: vi.fn() };
    const host = document.createElement("div");
    document.body.appendChild(host);
    const chats: ChatomChat[] = [];
    host.addEventListener("chatom:chat-ready", (event) => {
      chats.push((event as CustomEvent<{ chat: ChatomChat }>).detail.chat);
    });

    const el = document.createElement(TAG_NAME) as ChatomWidgetElement;
    el.setAttribute("base-url", "https://api.test/api/v1/chatom");
    el.setAttribute("actor-id", "42");
    el.setAttribute("actor-type", "staff");
    el.configure({ echo });
    host.appendChild(el);
    await flush();
    await nextTick();

    expect(el.getConfig().actorType).toBe("staff");
    expect(chats).toHaveLength(1);
    expect(chats[0]?.effectiveActor).toEqual({ type: "staff", id: "42" });
    expect(echo.private).toHaveBeenCalledWith("chatom.user.staff:42");

    el.setAttribute("actor-type", "agent");
    await flush();
    await nextTick();
    expect(chats).toHaveLength(2);
    expect(chats[1]?.effectiveActor).toEqual({ type: "agent", id: "42" });
    expect(echo.private).toHaveBeenCalledWith("chatom.user.agent:42");

    el.removeAttribute("actor-type");
    expect(el.getConfig().actorType).toBeUndefined();
    el.remove();
    await nextTick();
  });

  it("forwards credentials, spaceTransport, and HTTP interceptors into the widget ChatomClient", async () => {
    const calls: { url: string; headers: Record<string, string>; credentials: RequestCredentials | undefined }[] = [];
    const host = document.createElement("div");
    document.body.appendChild(host);
    let readyChat: ChatomChat | undefined;
    host.addEventListener("chatom:chat-ready", (event) => {
      readyChat = (event as CustomEvent<{ chat: ChatomChat }>).detail.chat;
    });

    const el = mount(host, {
      baseUrl: "https://api.test/api/v1/chatom",
      space: "helpdesk",
      spaceTransport: { header: "X-Chatom-Space" },
      credentials: "include",
      timeoutMs: 5000,
      onRequest: (ctx) => {
        ctx.headers["X-Widget-Trace"] = "1";
      },
      fetch: (url, init) => {
        calls.push({
          url,
          headers: { ...((init?.headers ?? {}) as Record<string, string>) },
          credentials: init?.credentials,
        });
        return Promise.resolve(new Response(JSON.stringify({ data: { id: "c1" } }), { status: 200 }));
      },
    });
    await flush();
    await nextTick();

    await readyChat?.client.channels.get("c1");
    expect(calls[0]?.url).toBe("https://api.test/api/v1/chatom/channels/c1");
    expect(calls[0]?.headers["X-Chatom-Space"]).toBe("helpdesk");
    expect(calls[0]?.headers["X-Widget-Trace"]).toBe("1");
    expect(calls[0]?.credentials).toBe("include");
    el.remove();
    await nextTick();
  });

  it("supports default-open attribute, variant=page, inline --chatom-* tokens, part landmarks, i18n, and resolveMention", async () => {
    const host = document.createElement("div");
    document.body.appendChild(host);

    // 1. default-open attribute parsing (boolean presence, "false", removal)
    const attrEl = document.createElement(TAG_NAME) as ChatomWidgetElement;
    attrEl.setAttribute("base-url", "https://api.test/api/v1/chatom");
    attrEl.setAttribute("default-open", "");
    attrEl.setAttribute("variant", "popup");
    attrEl.configure({
      fetch: () => Promise.resolve(new Response(JSON.stringify({ data: [], meta: { next_cursor: null } }), { status: 200 })),
      labels: { messages: "Inbox", openChat: "Launch Chat" },
      tokens: { accent: "#ff3366", "--chatom-radius": "12px", "background-image": "url(bad)" },
    });
    host.appendChild(attrEl);
    await flush();
    await nextTick();

    expect(attrEl.getConfig().defaultOpen).toBe(true);
    expect(attrEl.shadowRoot?.querySelector('[part="launcher"]')?.getAttribute("aria-label")).toBe("Launch Chat");
    expect(attrEl.shadowRoot?.querySelector('[part="window"]')).not.toBeNull();
    expect(attrEl.shadowRoot?.querySelector('[part="header"]')?.textContent).toContain("Inbox");

    const widgetRootEl = attrEl.shadowRoot?.querySelector<HTMLElement>(".chatom-widget");
    expect(widgetRootEl?.style.getPropertyValue("--chatom-accent")).toBe("#ff3366");
    expect(widgetRootEl?.style.getPropertyValue("--chatom-radius")).toBe("12px");
    expect(widgetRootEl?.style.getPropertyValue("background-image")).toBe("");

    attrEl.setAttribute("default-open", "false");
    expect(attrEl.getConfig().defaultOpen).toBe(false);
    attrEl.removeAttribute("default-open");
    expect(attrEl.getConfig().defaultOpen).toBeUndefined();
    attrEl.remove();
    await nextTick();

    // 2. variant="page" with resolveMention, labels, formatTime, and formatDay
    const channel = {
      id: "c1",
      name: "General",
      type: "public",
      member_count: 1,
      last_message_at: "2026-07-02T09:15:00.000Z",
      created_at: "2026-07-02T09:00:00.000Z",
      updated_at: "2026-07-02T09:15:00.000Z",
      archived_at: null,
      locked_at: null,
      title: null,
      revision: 1,
    };
    const pageEl = mount(host, {
      baseUrl: "https://api.test/api/v1/chatom",
      actorId: "me",
      variant: "page",
      labels: { noMessages: "Nada", send: "Go" },
      formatTime: (iso) => `AT-${iso.slice(11, 16)}`,
      formatDay: (iso) => `DAY-${iso.slice(0, 10)}`,
      resolveMention: {
        actorFor: (handle) => (handle === "alice" ? { type: "user", id: "u-alice" } : undefined),
        nameFor: (handle) => (handle === "alice" ? "Alice Smith" : undefined),
      },
      fetch: (url) => {
        if (url.includes("/recovery")) {
          return Promise.resolve(new Response(JSON.stringify({
            channel,
            messages: [{
              id: "m1",
              channel_id: "c1",
              sender: { type: "user", id: "other" },
              type: "regular",
              status: "sent",
              position: 1,
              revision: 1,
              visible: true,
              deleted: false,
              body: "Hi @alice",
              content: null,
              nodes: [],
              silent: false,
              reply_to_id: null,
              parent_id: null,
              client_message_id: null,
              extra_data: null,
              edited_at: null,
              created_at: "2026-07-02T09:15:00.000Z",
              updated_at: "2026-07-02T09:15:00.000Z",
            }],
            members: [],
            reactions: [],
            pins: [],
            viewer: { last_read_position: null, unread_count: 0 },
            high_position: 1,
            history_cursor: null,
            checkpoint: "cp1",
            disposition: "replace",
          }), { status: 200 }));
        }
        return Promise.resolve(new Response(JSON.stringify({ data: [channel], meta: { next_cursor: null } }), { status: 200 }));
      },
    });
    await flush();
    await nextTick();

    expect(pageEl.shadowRoot?.querySelector(".chatom-widget-host--page")).not.toBeNull();
    expect(pageEl.shadowRoot?.querySelector('[part="launcher"]')).toBeNull();
    expect(pageEl.shadowRoot?.querySelector('[part="window"]')).not.toBeNull();
    expect(pageEl.shadowRoot?.querySelector(".chatom-channel-list__time")?.textContent.trim()).toBe("AT-09:15");

    pageEl.shadowRoot?.querySelector<HTMLButtonElement>('[data-testid="channel-list-item"]')?.click();
    await flush();
    await nextTick();

    expect(pageEl.shadowRoot?.querySelector(".chatom-date-divider")?.textContent.trim()).toBe("DAY-2026-07-02");
    expect(pageEl.shadowRoot?.querySelector(".chatom-message__time")?.textContent.trim()).toBe("AT-09:15");
    expect(pageEl.shadowRoot?.querySelector(".chatom-mention--link")?.textContent).toBe("@Alice Smith");
    expect(pageEl.shadowRoot?.querySelector('[data-testid="composer-send"]')?.textContent.trim()).toBe("Go");
    pageEl.remove();
    await nextTick();
  });
});



