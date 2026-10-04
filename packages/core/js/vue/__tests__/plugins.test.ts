import { describe, expect, it } from "vitest";
import { defineComponent, h } from "vue";
import { mount } from "@vue/test-utils";
import type {
  ChatomPlugin,
  MessageDocument,
  MessageExtension,
} from "@axiomasoft/chatom";
import {
  ChatomContent,
  createChatom,
  registerNodeRenderer,
  RendererRegistry,
  ChatomRegistryError,
} from "../index.js";

const First = defineComponent(() => () => h("b", "first"));
const Second = defineComponent(() => () => h("b", "second"));
const plugin: ChatomPlugin<typeof First> = {
  id: "acme.badge",
  renderers: { "acme.badge": First },
};
const doc: MessageDocument = {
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

describe("plugin renderers", () => {
  it("rejects duplicate slugs and permits an explicit replacement", () => {
    const registry = new RendererRegistry<typeof First>();
    registry.register("acme.badge", First);
    expect(() => { registry.register("acme.badge", Second); }).toThrow(
      new ChatomRegistryError('Renderer already registered for "acme.badge"'),
    );
    registry.register("acme.badge", Second, { replace: true });
    expect(registry.freeze()["acme.badge"]).toBe(Second);
    expect(Object.isFrozen(registry.freeze())).toBe(true);
  });

  it("keeps applications isolated, including reuse of an installer", () => {
    const installer = createChatom({ plugins: [plugin] });
    const first = mount(ChatomContent, {
      props: { doc },
      global: { plugins: [installer] },
    });
    const second = mount(ChatomContent, { props: { doc } });
    expect(first.text()).toBe("first");
    expect(second.text()).toBe("badge preview");
  });

  it("rejects two plugin factories with the same renderer", () => {
    expect(() =>
      mount(ChatomContent, {
        props: { doc },
        global: { plugins: [createChatom({ plugins: [plugin, plugin] })] },
      }),
    ).toThrow('Renderer already registered for "acme.badge"');
  });

  it("checks repeated local registrations and keeps replacements in the subtree", () => {
    const Host = defineComponent({
      setup() {
        registerNodeRenderer("acme.badge", First);
        expect(() => { registerNodeRenderer("acme.badge", Second); }).toThrow(
          ChatomRegistryError,
        );
        registerNodeRenderer("acme.badge", Second, { replace: true });
        return () => h(ChatomContent, { doc });
      },
    });
    expect(mount(Host).text()).toBe("second");
    expect(mount(ChatomContent, { props: { doc } }).text()).toBe(
      "badge preview",
    );
  });

  it("uses fallback for unknown server state despite a registered renderer", async () => {
    const nodes: MessageExtension[] = [
      {
        reason: null,
        type: "acme.badge",
        instanceId: "badge-1",
        version: 2,
        data: {},
        fallbackText: "future badge",
        status: "unknown",
      },
    ];
    const wrapper = mount(ChatomContent, {
      props: { doc, nodes },
      global: { plugins: [createChatom({ plugins: [plugin] })] },
    });
    expect(wrapper.text()).toBe("future badge");
    expect(wrapper.find('[data-node-type="extension"]').exists()).toBe(true);
    await wrapper.setProps({ nodes: [] });
    expect(wrapper.text()).toBe("first");
  });
});
