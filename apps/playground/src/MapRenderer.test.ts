/**
 * Light unit test for the playground-only render-only `MapRenderer` (`chatom.map`,
 * Slice 7c). Verifies it renders the coordinate card, builds a SAFE "open in maps"
 * url, guards an unsafe tile url, and degrades to fallbackText on missing coords —
 * the cheap inline render-only tier, no core change, no backend.
 */
import { describe, expect, it } from "vitest";
import { mount } from "@vue/test-utils";
import type { ChatomExtensionNode } from "@axiomasoft/chatom";
import MapRenderer from "./MapRenderer.vue";

function mapNode(data: Record<string, unknown>, fallbackText = "📍 Location"): ChatomExtensionNode {
  return {
    type: "extension",
    attrs: {
      ext: "chatom.map",
      instanceId: "map-1",
      version: 1,
      data,
      fallbackText,
    },
  };
}

describe("MapRenderer (chatom.map)", () => {
  it("renders the label + coordinates and a SAFE open-in-maps link", () => {
    const wrapper = mount(MapRenderer, {
      props: { node: mapNode({ lat: 48.8584, lng: 2.2945, zoom: 15, label: "Eiffel Tower" }) },
    });
    expect(wrapper.find(".chatom-map__label").text()).toBe("📍 Eiffel Tower");
    expect(wrapper.find(".chatom-map__coords").text()).toBe("48.8584, 2.2945");

    const link = wrapper.find("a.chatom-map__link");
    expect(link.exists()).toBe(true);
    const href = link.attributes("href") ?? "";
    expect(href.startsWith("https://www.openstreetmap.org/")).toBe(true);
    expect(href).toContain("mlat=48.8584");
    expect(href).toContain("mlon=2.2945");
    expect(link.attributes("rel")).toBe("noopener noreferrer");
  });

  it("renders a SAFE static tile image (lazy) and drops an unsafe one", () => {
    const safe = mount(MapRenderer, {
      props: {
        node: mapNode({ lat: 1, lng: 2, tileUrl: "https://cdn.test/tile.png" }),
      },
    });
    const img = safe.find("img.chatom-map__tile");
    expect(img.exists()).toBe(true);
    expect(img.attributes("src")).toBe("https://cdn.test/tile.png");
    expect(img.attributes("loading")).toBe("lazy");

    const unsafe = mount(MapRenderer, {
      props: {
        node: mapNode({ lat: 1, lng: 2, tileUrl: "javascript:alert(1)" }),
      },
    });
    // The unsafe tile is dropped, but the card (with safe coords) still renders.
    expect(unsafe.find("img.chatom-map__tile").exists()).toBe(false);
    expect(unsafe.find(".chatom-map__coords").text()).toBe("1, 2");
  });

  it("degrades to fallbackText (no throw) when coordinates are missing", () => {
    let wrapper!: ReturnType<typeof mount>;
    expect(() => {
      wrapper = mount(MapRenderer, {
        props: { node: mapNode({ label: "no coords" }, "📍 Somewhere") },
      });
    }).not.toThrow();
    expect(wrapper.find(".chatom-map--missing").text()).toBe("📍 Somewhere");
    expect(wrapper.find("a").exists()).toBe(false);
  });

  it("does not build a link from a non-numeric coordinate", () => {
    const wrapper = mount(MapRenderer, {
      props: { node: mapNode({ lat: "x" as unknown as number, lng: 2 }) },
    });
    // lat invalid → no coords → fallback card, no executable href.
    expect(wrapper.find(".chatom-map--missing").exists()).toBe(true);
    expect(wrapper.find("a").exists()).toBe(false);
  });
});
