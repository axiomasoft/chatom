/** Pure voice-message model helpers shared by the Vue and React renderers. */

import type { Attachment, ChatomExtensionNode } from "@axiomasoft/chatom";
import type { VoiceMessageData } from "../generated/index.js";

const MAX_WAVEFORM_BARS = 128;
const CONTROL_CHARS = /[\u0000-\u001F\u007F]/;
const RELATIVE_ORIGIN = "https://chatom.invalid";

/** Uniform fallback bars rendered when waveform peaks are absent. */
export const PLACEHOLDER_BARS: readonly number[] = Array<number>(32).fill(40);

/** Playback speed cycle shared by Vue and React controls. */
export const SPEED_STEPS = [1, 1.5, 2] as const;

/** Validate an http(s) URL or single-slash same-origin path for audio playback. */
export function playableVoiceUrl(value: unknown): string | undefined {
  if (typeof value !== "string") return undefined;
  const trimmed = value.trim();
  if (!trimmed || CONTROL_CHARS.test(trimmed)) return undefined;
  if (trimmed.startsWith("/")) {
    if (trimmed.startsWith("//") || trimmed.startsWith("/\\")) return undefined;
    try {
      const parsed = new URL(trimmed, RELATIVE_ORIGIN);
      return parsed.origin === RELATIVE_ORIGIN ? trimmed : undefined;
    } catch {
      return undefined;
    }
  }
  if (!/^https?:\/\/\S/i.test(trimmed)) return undefined;
  const afterScheme = trimmed.slice(trimmed.indexOf("://") + 3);
  const authority = afterScheme.split(/[/?#]/, 1)[0] ?? "";
  if (authority.includes("\\")) return undefined;
  try {
    const { protocol } = new URL(trimmed);
    return protocol === "http:" || protocol === "https:" ? trimmed : undefined;
  } catch {
    return undefined;
  }
}

/** Normalize waveform peaks to 0..100 and cap at 128 bars. */
export function downsamplePeaks(raw: unknown): number[] {
  if (!Array.isArray(raw)) return [];
  const finite = raw
    .filter((v): v is number => typeof v === "number" && Number.isFinite(v))
    .map((v) => Math.min(100, Math.max(0, v)));
  return finite.length <= MAX_WAVEFORM_BARS
    ? finite
    : Array.from(
        { length: MAX_WAVEFORM_BARS },
        (_, i) => finite[Math.floor((i * finite.length) / MAX_WAVEFORM_BARS)] ?? 0,
      );
}

/** Format milliseconds as `m:ss`. */
export function formatDuration(ms: number): string {
  const totalSeconds = Math.floor(Math.max(0, ms) / 1000);
  return `${String(Math.floor(totalSeconds / 60))}:${String(totalSeconds % 60).padStart(2, "0")}`;
}

/** Resolve a `chatom.voice-message` node against its attachments into playback metadata. */
export function resolveVoicePayload(
  node: ChatomExtensionNode,
  state: Record<string, unknown> | undefined,
  attachments: readonly Attachment[] | undefined,
): { attachment: Attachment | null; url: string | undefined; durationMs: number; peaks: number[] } {
  const data = state ?? (node.attrs as { data?: Record<string, unknown> } | undefined)?.data ?? {};
  const raw = data.attachmentIndex;
  const index: VoiceMessageData["attachmentIndex"] =
    typeof raw === "number" && Number.isInteger(raw) && raw >= 0 ? raw : 0;
  const found = attachments?.[index];
  const attachment = found?.type === "voice" ? found : null;
  const url = attachment ? playableVoiceUrl(attachment.url) : undefined;
  const meta =
    attachment?.meta && typeof attachment.meta === "object"
      ? (attachment.meta as Record<string, unknown>)
      : {};
  const durationMs =
    typeof meta.duration_ms === "number" && Number.isFinite(meta.duration_ms) && meta.duration_ms >= 0
      ? meta.duration_ms
      : 0;
  return { attachment, url, durationMs, peaks: downsamplePeaks(meta.waveform_peaks) };
}
