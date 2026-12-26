import { describe, expect, it } from "vitest";
import {
  downsamplePeaks,
  formatDuration,
  playableVoiceUrl,
} from "../../shared/voiceModel.js";

describe("voiceModel helpers", () => {
  it("validates playable voice-message URLs with new URL() and single-slash same-origin paths", () => {
    expect(playableVoiceUrl("https://cdn.example.test/clip.ogg")).toBe("https://cdn.example.test/clip.ogg");
    expect(playableVoiceUrl("http://cdn.example.test/clip.ogg")).toBe("http://cdn.example.test/clip.ogg");
    expect(playableVoiceUrl("/storage/voice-message/1.ogg")).toBe("/storage/voice-message/1.ogg");

    expect(playableVoiceUrl(null)).toBeUndefined();
    expect(playableVoiceUrl("   ")).toBeUndefined();
    expect(playableVoiceUrl("//evil.test/clip.ogg")).toBeUndefined();
    expect(playableVoiceUrl("/\\evil.com/clip.ogg")).toBeUndefined();
    expect(playableVoiceUrl("/\\/evil.com/clip.ogg")).toBeUndefined();
    expect(playableVoiceUrl("\\evil.com/clip.ogg")).toBeUndefined();
    expect(playableVoiceUrl("https://good.test\\@evil.test/clip.ogg")).toBeUndefined();
    expect(playableVoiceUrl("javascript:alert(1)")).toBeUndefined();
    expect(playableVoiceUrl("data:audio/ogg;base64,AAAA")).toBeUndefined();
    expect(playableVoiceUrl("https://")).toBeUndefined();
    expect(playableVoiceUrl("/audio/clip.ogg\u0007")).toBeUndefined();
  });

  it("clamps finite waveform peaks and downsamples oversized arrays to 128 bars", () => {
    expect(downsamplePeaks(null)).toEqual([]);
    expect(downsamplePeaks([-10, 50, 140, NaN, Infinity, "x"])).toEqual([0, 50, 100]);
    expect(downsamplePeaks(Array.from({ length: 300 }, (_, i) => i % 101))).toHaveLength(128);
  });

  it("formats durations as m:ss while clamping negative values", () => {
    expect(formatDuration(-500)).toBe("0:00");
    expect(formatDuration(18342)).toBe("0:18");
    expect(formatDuration(83000)).toBe("1:23");
  });
});
