/**
 * Tests — `@axiomasoft/chatom-voice-message/vue` `VoiceMessageRenderer`.
 *
 * The renderer is RENDER-ONLY: it resolves the voice attachment from the message
 * `attachments[]` (threaded exactly as `ChatomContent` passes it — via the
 * `attachments` prop) and plays it through a single `HTMLAudioElement`. happy-dom
 * has no real audio, so we install a `StubAudio` (records play/pause, exposes
 * currentTime/playbackRate, fires timeupdate/ended) and assert component STATE +
 * audio calls, not decoding.
 *
 * Covers: bar count/height from peaks; duration formatting (sub- and >1-min);
 * play toggles state + calls play()/pause(); speed cycles 1x→1.5x→2x→1x and sets
 * playbackRate; a seek click sets currentTime ≈ fraction×duration; the progress
 * overlay advances on a timeupdate; and graceful degrade (missing attachment →
 * fallbackText, no throw; missing peaks → placeholder strip, still playable).
 */
import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { nextTick } from "vue";
import { mount } from "@vue/test-utils";
import VoiceMessageRenderer from "../VoiceMessageRenderer.vue";
import {
  StubAudio,
  installAudioStub,
  voiceAttachment,
  voiceDoc,
} from "./helpers.js";
import type { Attachment } from "@axiomasoft/chatom";

let restore: () => void;

beforeEach(() => {
  restore = installAudioStub();
});

afterEach(() => {
  restore();
});

/** The `chatom.voice-message` node the doc carries — the exact prop ChatomContent passes. */
function voiceNode(attachmentIndex = 0, fallbackText = "🎤 Voice message") {
  return voiceDoc(attachmentIndex, fallbackText).content[0];
}

/** Mount the renderer with the props ChatomContent threads to every extension. */
function mountVoice(
  attachments: readonly Attachment[],
  attachmentIndex = 0,
  fallbackText = "🎤 Voice message",
) {
  return mount(VoiceMessageRenderer, {
    props: {
      node: voiceNode(attachmentIndex, fallbackText) as never,
      attachments,
      channelId: "c",
      messageId: "m-1",
      instanceId: "voice-1",
    },
  });
}

describe("VoiceMessageRenderer (chatom.voice-message) — waveform", () => {
  it("renders one bar per waveform peak, height reflecting the peak", () => {
    const peaks = [10, 50, 90, 30, 70];
    const wrapper = mountVoice([
      voiceAttachment({ meta: { duration_ms: 18342, waveform_peaks: peaks } }),
    ]);

    const bars = wrapper.findAll('[data-testid="voice-bar"]');
    expect(bars).toHaveLength(peaks.length);
    // The tallest peak (90) yields a taller bar than the shortest (10).
    const height = (i: number) => required(bars[i]).attributes("style") ?? "";
    expect(height(2)).toContain("height: 90%");
    expect(height(0)).toContain("height: 10%");
  });
});

describe("VoiceMessageRenderer (chatom.voice-message) — duration", () => {
  it("formats a sub-minute duration as 0:18", () => {
    const wrapper = mountVoice([
      voiceAttachment({ meta: { duration_ms: 18342, waveform_peaks: [10] } }),
    ]);
    expect(wrapper.find('[data-testid="voice-duration"]').text()).toBe("0:18");
  });

  it("formats a >1-minute duration as 1:23", () => {
    const wrapper = mountVoice([
      voiceAttachment({ meta: { duration_ms: 83000, waveform_peaks: [10] } }),
    ]);
    expect(wrapper.find('[data-testid="voice-duration"]').text()).toBe("1:23");
  });
});

describe("VoiceMessageRenderer (chatom.voice-message) — playback", () => {
  it("toggles playing state and calls audio.play()/pause()", async () => {
    const wrapper = mountVoice([voiceAttachment()]);
    const play = wrapper.find('[data-testid="voice-play"]');

    expect(play.attributes("aria-pressed")).toBe("false");
    expect(play.attributes("aria-label")).toBe("Play");

    await play.trigger("click");
    await nextTick();
    const audio = required(StubAudio.last);
    expect(audio.playCalls.length).toBe(1);
    expect(play.attributes("aria-pressed")).toBe("true");
    expect(play.attributes("aria-label")).toBe("Pause");

    await play.trigger("click");
    await nextTick();
    expect(audio.pauseCalls.length).toBe(1);
    expect(play.attributes("aria-pressed")).toBe("false");
  });
});

describe("VoiceMessageRenderer (chatom.voice-message) — speed", () => {
  it("cycles 1x → 1.5x → 2x → 1x and sets audio.playbackRate", async () => {
    const wrapper = mountVoice([voiceAttachment()]);
    const speed = wrapper.find('[data-testid="voice-speed"]');
    // Start playing so an audio element exists to receive the rate.
    await wrapper.find('[data-testid="voice-play"]').trigger("click");
    const audio = required(StubAudio.last);

    expect(speed.text()).toBe("1x");
    expect(audio.playbackRate).toBe(1);

    await speed.trigger("click");
    expect(speed.text()).toBe("1.5x");
    expect(audio.playbackRate).toBe(1.5);

    await speed.trigger("click");
    expect(speed.text()).toBe("2x");
    expect(audio.playbackRate).toBe(2);

    await speed.trigger("click");
    expect(speed.text()).toBe("1x");
    expect(audio.playbackRate).toBe(1);
  });
});

describe("VoiceMessageRenderer (chatom.voice-message) — seek", () => {
  it("a click at fraction f on the waveform sets currentTime ≈ f×duration", async () => {
    const durationMs = 20000;
    const wrapper = mountVoice([
      voiceAttachment({ meta: { duration_ms: durationMs, waveform_peaks: [10, 20, 30] } }),
    ]);
    const waveform = wrapper.find('[data-testid="voice-waveform"]');
    // Stub the box so clientX maps to a known fraction: [0..200], click at 150 → 0.75.
    (waveform.element as HTMLElement).getBoundingClientRect = () =>
      ({ left: 0, width: 200, top: 0, height: 32, right: 200, bottom: 32, x: 0, y: 0, toJSON() { /* No operation is required for this lifecycle callback. */ } });

    await waveform.trigger("pointerdown", { clientX: 150 });
    await nextTick();

    const audio = required(StubAudio.last);
    // 0.75 × 20000ms = 15000ms = 15s.
    expect(audio.currentTime).toBeCloseTo(15, 3);
    // The progress overlay reflects the seek (75%).
    expect(wrapper.find('[data-testid="voice-progress"]').attributes("style")).toContain(
      "width: 75%",
    );
  });
});

describe("VoiceMessageRenderer (chatom.voice-message) — progress", () => {
  it("advances the progress overlay on a simulated timeupdate", async () => {
    const wrapper = mountVoice([
      voiceAttachment({ meta: { duration_ms: 10000, waveform_peaks: [10, 20] } }),
    ]);
    await wrapper.find('[data-testid="voice-play"]').trigger("click");
    const audio = required(StubAudio.last);

    // Simulate playback reaching 4s of a 10s clip → 40%.
    audio.currentTime = 4;
    audio.fire("timeupdate");
    await nextTick();

    expect(wrapper.find('[data-testid="voice-progress"]').attributes("style")).toContain(
      "width: 40%",
    );

    // ended resets progress to 0.
    audio.fire("ended");
    await nextTick();
    expect(wrapper.find('[data-testid="voice-progress"]').attributes("style")).toContain(
      "width: 0%",
    );
  });
});

describe("VoiceMessageRenderer (chatom.voice-message) — graceful degradation", () => {
  it("renders the fallbackText and does NOT throw when attachments are empty", () => {
    let wrapper!: ReturnType<typeof mount>;
    expect(() => {
      wrapper = mountVoice([], 0, "🎤 Voice message");
    }).not.toThrow();
    expect(wrapper.find('[data-testid="voice-play"]').exists()).toBe(false);
    expect(wrapper.find(".chatom-voice-message--inert").text()).toBe("🎤 Voice message");
  });

  it("renders the fallbackText for an out-of-range attachmentIndex", () => {
    const wrapper = mountVoice([voiceAttachment()], 5, "no clip");
    expect(wrapper.find('[data-testid="voice-play"]').exists()).toBe(false);
    expect(wrapper.find(".chatom-voice-message--inert").text()).toBe("no clip");
  });

  it("renders a flat placeholder strip (still playable) when peaks are missing", async () => {
    const wrapper = mountVoice([
      voiceAttachment({ meta: { duration_ms: 5000 } }),
    ]);
    const waveform = wrapper.find('[data-testid="voice-waveform"]');
    expect(waveform.classes()).toContain("chatom-voice-message__waveform--placeholder");
    // A placeholder strip still has bars, and playback still works.
    expect(wrapper.findAll('[data-testid="voice-bar"]').length).toBeGreaterThan(0);

    await wrapper.find('[data-testid="voice-play"]').trigger("click");
    await nextTick();
    expect(required(StubAudio.last).playCalls.length).toBe(1);
  });

  it("does not throw when meta is entirely absent", () => {
    expect(() => {
      mountVoice([voiceAttachment({ meta: null })]);
    }).not.toThrow();
  });

  it("caps oversized waveform peak arrays at 128 rendered bars and ignores control characters in URL", () => {
    const peaks = Array.from({ length: 500 }, (_, i) => i % 101);
    const wrapper = mountVoice([
      voiceAttachment({ url: "https://cdn.example.test/clip.ogg", meta: { duration_ms: 1000, waveform_peaks: peaks } }),
    ]);
    expect(wrapper.findAll('[data-testid="voice-bar"]')).toHaveLength(128);

    const dirty = mountVoice([
      voiceAttachment({ url: "/audio/clip.ogg\u0007", meta: { duration_ms: 1000, waveform_peaks: [10] } }),
    ]);
    expect(dirty.find('[data-testid="voice-play"]').exists()).toBe(true);
    void dirty.find('[data-testid="voice-play"]').trigger("click");
    expect(StubAudio.last).toBeUndefined();
  });
});

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
