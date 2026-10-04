import { afterEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, waitFor } from "@testing-library/react";
import type { NodeProps } from "@axiomasoft/chatom/react";
import { VoiceMessageRenderer } from "../index.js";
afterEach(cleanup);
it("plays local audio, changes speed and cleans up on unmount", async () => {
  const play = vi.spyOn(HTMLMediaElement.prototype, "play").mockResolvedValue();
  const pause = vi
    .spyOn(HTMLMediaElement.prototype, "pause")
    .mockImplementation(() => { /* No operation is required for this lifecycle callback. */ });
  const node: NodeProps["node"] = {
    type: "extension",
    attrs: {
      status: "ok",
      reason: null,
      ext: "chatom.voice-message",
      instanceId: "audio",
      version: 1,
      data: { attachmentIndex: 0 },
      fallbackText: "audio preview",
    },
  };
  const view = render(
    <VoiceMessageRenderer
      node={node}
      attachments={[
        {
          type: "voice",
          url: "https://cdn.test/clip",
          name: "clip",
          size_bytes: 1,
          meta: { duration_ms: 18342, waveform_peaks: [20, 60] },
        },
      ]}
    />,
  );
  expect(view.container.textContent).toContain("0:18");
  fireEvent.click(view.getByRole("button", { name: "Play" }));
  await waitFor(() => { expect(view.getByRole("button", { name: "Pause" })).toBeTruthy(); },
  );
  fireEvent.click(view.getByRole("button", { name: "Playback speed 1x" }));
  expect(view.container.querySelector("audio")?.playbackRate).toBe(1.5);
  view.unmount();
  expect(play).toHaveBeenCalledOnce();
  expect(pause).toHaveBeenCalled();
  vi.restoreAllMocks();
});
it("degrades safely without an audio attachment", () => {
  const node: NodeProps["node"] = {
    type: "extension",
    attrs: {
      status: "ok",
      reason: null,
      ext: "chatom.voice-message",
      instanceId: "v",
      version: 1,
      data: {},
      fallbackText: "audio preview",
    },
  };
  const view = render(<VoiceMessageRenderer node={node} />);
  expect(view.container.textContent).toBe("audio preview");
  expect(view.container.querySelector("audio")).toBeNull();
});
