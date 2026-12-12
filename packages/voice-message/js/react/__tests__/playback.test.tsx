import { afterEach, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, waitFor } from "@testing-library/react";
import type { Attachment } from "@axiomasoft/chatom";
import type { NodeProps } from "@axiomasoft/chatom/react";
import { VoiceMessageRenderer } from "../index.js";

afterEach(() => { cleanup(); vi.restoreAllMocks(); });
const node: NodeProps["node"] = {
  type: "extension",
  attrs: { status: "ok", reason: null, ext: "chatom.voice-message", instanceId: "clip", version: 1, data: {}, fallbackText: "audio preview" },
};
function attachment(over: Partial<Attachment> = {}): Attachment {
  return { type: "voice", url: "https://cdn.test/clip", name: "clip", size_bytes: 1, meta: { duration_ms: 20000, waveform_peaks: [10, 80] }, ...over };
}
function media(view: ReturnType<typeof render>): HTMLAudioElement {
  const audio = view.container.querySelector("audio");
  if (!audio) throw new Error("Expected an audio element.");
  return audio;
}
function mockMedia() {
  return {
    play: vi.spyOn(HTMLMediaElement.prototype, "play").mockResolvedValue(),
    pause: vi.spyOn(HTMLMediaElement.prototype, "pause").mockImplementation(() => { /* No media decoder runs in happy-dom. */ }),
  };
}

it("reflects native time updates, clamps keyboard seeking and resets when playback ends", async () => {
  const { pause } = mockMedia();
  const view = render(<VoiceMessageRenderer node={node} attachments={[attachment()]} />);
  const audio = media(view);
  const slider = view.getByRole("slider");
  fireEvent.click(view.getByRole("button", { name: "Play" }));
  await waitFor(() => { expect(view.getByRole("button", { name: "Pause" })).toBeTruthy(); });
  audio.currentTime = 8;
  fireEvent.timeUpdate(audio);
  expect(slider.getAttribute("aria-valuenow")).toBe("40");
  fireEvent.keyDown(slider, { key: "ArrowRight" });
  expect(audio.currentTime).toBe(13);
  fireEvent.keyDown(slider, { key: "ArrowLeft" });
  expect(audio.currentTime).toBe(8);
  fireEvent.keyDown(slider, { key: "End" });
  expect(audio.currentTime).toBe(20);
  fireEvent.keyDown(slider, { key: "ArrowRight" });
  expect(audio.currentTime).toBe(20);
  fireEvent.keyDown(slider, { key: "Home" });
  fireEvent.keyDown(slider, { key: "ArrowLeft" });
  expect(audio.currentTime).toBe(0);
  fireEvent.keyDown(slider, { key: "Enter" });
  expect(audio.currentTime).toBe(0);
  fireEvent.click(view.getByRole("button", { name: "Pause" }));
  expect(pause).toHaveBeenCalledOnce();
  expect(view.getByRole("button", { name: "Play" })).toBeTruthy();
  fireEvent.click(view.getByRole("button", { name: "Play" }));
  await waitFor(() => { expect(view.getByRole("button", { name: "Pause" })).toBeTruthy(); });
  audio.currentTime = 20;
  fireEvent.ended(audio);
  expect(audio.currentTime).toBe(0);
  expect(slider.getAttribute("aria-valuenow")).toBe("0");
  expect(view.getByRole("button", { name: "Play" })).toBeTruthy();
});

it("scrubs pointer input within the clip, ignores a zero width waveform and cycles speed", () => {
  mockMedia();
  const view = render(<VoiceMessageRenderer node={node} attachments={[attachment()]} />);
  const audio = media(view);
  const slider = view.getByRole("slider");
  vi.spyOn(slider, "getBoundingClientRect").mockReturnValue(new DOMRect(100, 0, 200, 32));
  fireEvent.pointerDown(slider, { clientX: 250 });
  expect(audio.currentTime).toBe(15);
  fireEvent.pointerDown(slider, { clientX: 500 });
  expect(audio.currentTime).toBe(20);
  fireEvent.pointerDown(slider, { clientX: 0 });
  expect(audio.currentTime).toBe(0);
  vi.spyOn(slider, "getBoundingClientRect").mockReturnValue(new DOMRect());
  fireEvent.pointerDown(slider, { clientX: 250 });
  expect(audio.currentTime).toBe(0);
  for (const [before, after] of [[1, 1.5], [1.5, 2], [2, 1]]) {
    fireEvent.click(view.getByRole("button", { name: `Playback speed ${String(before)}x` }));
    expect(audio.playbackRate).toBe(after);
  }
});

it("can pause a pending start and ignores its rejection after resuming", async () => {
  const { play, pause } = mockMedia();
  let reject!: (error: Error) => void;
  const first = new Promise<void>((_, fail) => { reject = fail; });
  play.mockReturnValueOnce(first);
  const view = render(<VoiceMessageRenderer node={node} attachments={[attachment()]} />);
  const button = view.getByRole("button", { name: "Play" });
  fireEvent.click(button);
  fireEvent.click(button);
  expect(pause).toHaveBeenCalledOnce();
  fireEvent.click(button);
  await act(async () => {
    reject(new Error("interrupted"));
    await first.catch(() => undefined);
  });
  expect(play).toHaveBeenCalledTimes(2);
  expect(button.getAttribute("aria-label")).toBe("Pause");
});

it("recovers after a rejected play and pauses the old element when the source changes", async () => {
  const { play, pause } = mockMedia();
  play.mockRejectedValueOnce(new Error("Playback denied"));
  const view = render(<VoiceMessageRenderer node={node} attachments={[attachment()]} />);
  const old = media(view);
  fireEvent.click(view.getByRole("button", { name: "Play" }));
  await waitFor(() => { expect(play).toHaveBeenCalledOnce(); });
  expect(view.getByRole("button", { name: "Play" }).getAttribute("aria-pressed")).toBe("false");
  fireEvent.click(view.getByRole("button", { name: "Play" }));
  await waitFor(() => { expect(view.getByRole("button", { name: "Pause" })).toBeTruthy(); });
  old.currentTime = 12;
  fireEvent.timeUpdate(old);
  view.rerender(<VoiceMessageRenderer node={node} attachments={[attachment({ url: "https://cdn.test/replacement" })]} />);
  expect(pause.mock.instances).toContain(old);
  expect(media(view)).not.toBe(old);
  expect(view.getByRole("slider").getAttribute("aria-valuenow")).toBe("0");
  expect(view.getByRole("button", { name: "Play" })).toBeTruthy();
  const current = media(view);
  view.unmount();
  expect(pause.mock.instances).toContain(current);
});

it("normalizes malformed metadata and rejects unsafe or non-voice attachments", () => {
  mockMedia();
  const view = render(<VoiceMessageRenderer node={node} state={{ attachmentIndex: -1 }} attachments={[attachment({ meta: { duration_ms: Infinity, waveform_peaks: ["bad", NaN, -20, 180] } })]} />);
  expect(view.container.textContent).toContain("0:00");
  const bars = view.container.querySelectorAll(".chatom-voice-message__bar");
  expect(bars).toHaveLength(2);
  expect(bars[0]?.getAttribute("style")).toContain("8%");
  expect(bars[1]?.getAttribute("style")).toContain("100%");
  fireEvent.timeUpdate(media(view));
  expect(view.getByRole("slider").getAttribute("aria-valuenow")).toBe("0");
  view.rerender(<VoiceMessageRenderer node={node} attachments={[attachment({ meta: null })]} />);
  expect(view.container.querySelectorAll(".chatom-voice-message__bar")).toHaveLength(32);
  view.rerender(<VoiceMessageRenderer node={node} attachments={[attachment({ url: "javascript:alert(1)" })]} />);
  expect(view.getByRole("note").textContent).toBe("audio preview");
  view.rerender(<VoiceMessageRenderer node={node} attachments={[attachment({ type: "file" })]} />);
  expect(view.container.querySelector("audio")).toBeNull();
});
