import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { mount } from "@vue/test-utils";
import { nextTick } from "vue";
import type { ChatomExtensionNode } from "@axiomasoft/chatom";
import VoiceMessageRenderer from "../VoiceMessageRenderer.vue";
import { voiceAttachment } from "./helpers.js";

const node: ChatomExtensionNode = {
  type: "extension",
  attrs: { ext: "chatom.voice-message", instanceId: "clip", version: 1, data: {}, fallbackText: "audio preview" },
};
function mockMedia() {
  return {
    play: vi.spyOn(HTMLMediaElement.prototype, "play").mockResolvedValue(),
    pause: vi.spyOn(HTMLMediaElement.prototype, "pause").mockImplementation(() => { /* Native media events are available without an audio decoder. */ }),
  };
}
let mediaSpies: ReturnType<typeof mockMedia>;
const wrappers: ReturnType<typeof mount>[] = [];
beforeEach(() => {
  mediaSpies = mockMedia();
});
afterEach(() => {
  for (const wrapper of wrappers) wrapper.unmount();
  wrappers.length = 0;
  vi.restoreAllMocks();
});
function create(meta: Record<string, unknown> | null = { duration_ms: 20000 }) {
  const wrapper = mount(VoiceMessageRenderer, { props: { node, attachments: [voiceAttachment({ meta })] } });
  wrappers.push(wrapper);
  return wrapper;
}
function audio(): HTMLMediaElement {
  const current: unknown = mediaSpies.play.mock.contexts.at(-1);
  if (!(current instanceof HTMLMediaElement)) throw new Error("Expected playback to create an audio element.");
  return current;
}

it("handles native timeupdate and ended events and detaches the stale source", async () => {
  const wrapper = create();
  const play = wrapper.get('[data-testid="voice-play"]');
  await play.trigger("click");
  const old = audio();
  old.currentTime = 8;
  old.dispatchEvent(new Event("timeupdate"));
  await nextTick();
  expect(wrapper.get('[role="slider"]').attributes("aria-valuenow")).toBe("40");
  old.dispatchEvent(new Event("ended"));
  await nextTick();
  expect(old.currentTime).toBe(0);
  expect(play.attributes("aria-pressed")).toBe("false");
  old.currentTime = 12;
  old.dispatchEvent(new Event("timeupdate"));
  await nextTick();
  await wrapper.setProps({ attachments: [voiceAttachment({ url: "https://cdn.test/next", meta: { duration_ms: 20000 } })] });
  expect(mediaSpies.pause).toHaveBeenCalledOnce();
  old.currentTime = 19;
  old.dispatchEvent(new Event("timeupdate"));
  old.dispatchEvent(new Event("ended"));
  await nextTick();
  expect(wrapper.get('[role="slider"]').attributes("aria-valuenow")).toBe("0");
  await play.trigger("click");
  expect(audio()).not.toBe(old);
  expect(audio().src).toBe("https://cdn.test/next");
  const current = audio();
  wrapper.unmount();
  expect(mediaSpies.pause).toHaveBeenCalledTimes(2);
  current.currentTime = 10;
  current.dispatchEvent(new Event("timeupdate"));
  expect(mediaSpies.pause).toHaveBeenCalledTimes(2);
});

it("ignores a late play rejection after switching to a new clip", async () => {
  let reject!: (error: Error) => void;
  const first = new Promise<void>((_, fail) => { reject = fail; });
  mediaSpies.play.mockReturnValueOnce(first);
  const wrapper = create();
  const play = wrapper.get('[data-testid="voice-play"]');
  await play.trigger("click");
  await wrapper.setProps({ attachments: [voiceAttachment({ url: "https://cdn.test/next" })] });
  await play.trigger("click");
  reject(new Error("old clip interrupted"));
  await first.catch(() => undefined);
  await nextTick();
  expect(play.attributes("aria-label")).toBe("Pause");
  await play.trigger("click");
  expect(mediaSpies.play).toHaveBeenCalledTimes(2);
  expect(mediaSpies.pause).toHaveBeenCalledTimes(2);
});

it("recovers from rejected playback and applies a speed selected before playback starts", async () => {
  const wrapper = create();
  await wrapper.get('[data-testid="voice-speed"]').trigger("click");
  expect(wrapper.get('[data-testid="voice-speed"]').text()).toBe("1.5x");
  const play = mediaSpies.play;
  play.mockRejectedValueOnce(new Error("Autoplay rejected"));
  await wrapper.get('[data-testid="voice-play"]').trigger("click");
  await nextTick();
  expect(wrapper.get('[data-testid="voice-play"]').attributes("aria-pressed")).toBe("false");
  await wrapper.get('[data-testid="voice-play"]').trigger("click");
  expect(audio().playbackRate).toBe(1.5);
  expect(wrapper.get('[data-testid="voice-play"]').attributes("aria-label")).toBe("Pause");
  expect(play).toHaveBeenCalledTimes(2);
});

it("supports drag seeking, stops dragging on leave, and handles keyboard bounds", async () => {
  const wrapper = create();
  await wrapper.get('[data-testid="voice-play"]').trigger("click");
  const slider = wrapper.get('[role="slider"]');
  vi.spyOn(slider.element, "getBoundingClientRect").mockReturnValue(new DOMRect(100, 0, 200, 32));
  await slider.trigger("pointermove", { clientX: 200 });
  expect(audio().currentTime).toBe(0);
  await slider.trigger("pointerdown", { clientX: 200 });
  expect(audio().currentTime).toBe(10);
  await slider.trigger("pointermove", { clientX: 400 });
  expect(audio().currentTime).toBe(20);
  await slider.trigger("pointerleave");
  await slider.trigger("pointermove", { clientX: 100 });
  expect(audio().currentTime).toBe(20);
  await slider.trigger("keydown", { key: "Home" });
  expect(audio().currentTime).toBe(0);
  await slider.trigger("keydown", { key: "ArrowRight" });
  expect(audio().currentTime).toBe(1);
  await slider.trigger("keydown", { key: "ArrowUp" });
  expect(audio().currentTime).toBe(2);
  await slider.trigger("keydown", { key: "ArrowLeft" });
  expect(audio().currentTime).toBe(1);
  await slider.trigger("keydown", { key: "ArrowDown" });
  expect(audio().currentTime).toBe(0);
  await slider.trigger("keydown", { key: "End" });
  expect(audio().currentTime).toBe(20);
  await slider.trigger("keydown", { key: "Enter" });
  expect(audio().currentTime).toBe(20);
  vi.spyOn(slider.element, "getBoundingClientRect").mockReturnValue(new DOMRect());
  await slider.trigger("pointerdown", { clientX: 200 });
  expect(audio().currentTime).toBe(0);
  await slider.trigger("pointerup");
});

it("avoids playback for an empty URL and seeking when duration metadata is invalid", async () => {
  const wrapper = create({ duration_ms: -1, waveform_peaks: ["bad", Infinity, -10, 180] });
  expect(wrapper.get('[data-testid="voice-duration"]').text()).toBe("0:00");
  const bars = wrapper.findAll('[data-testid="voice-bar"]');
  expect(bars).toHaveLength(2);
  expect(bars[0]?.attributes("style")).toContain("8%");
  expect(bars[1]?.attributes("style")).toContain("100%");
  await wrapper.get('[role="slider"]').trigger("keydown", { key: "End" });
  expect(mediaSpies.play).not.toHaveBeenCalled();
  await wrapper.setProps({ attachments: [voiceAttachment({ url: "", meta: { duration_ms: 20000 } })] });
  await wrapper.get('[data-testid="voice-play"]').trigger("click");
  expect(wrapper.get('[data-testid="voice-play"]').attributes("aria-pressed")).toBe("false");
  expect(mediaSpies.play).not.toHaveBeenCalled();
  await wrapper.get('[role="slider"]').trigger("keydown", { key: "End" });
  expect(wrapper.get('[role="slider"]').attributes("aria-valuenow")).toBe("100");
});
