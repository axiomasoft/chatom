import type { VoiceMessageData } from "../generated/index.js";
import { useEffect, useRef, useState, type ReactNode } from "react";
import type { NodeProps } from "@axiomasoft/chatom/react";
import "./style.css";

const MAX_WAVEFORM_BARS = 128;

function playableVoiceUrl(value: unknown): string | undefined {
  if (typeof value !== "string") return undefined;
  const trimmed = value.trim();
  if (trimmed === "" || /[\u0000-\u001F\u007F]/.test(trimmed)) return undefined;
  if (/^https?:\/\/\S/i.test(trimmed)) return trimmed;
  return trimmed.startsWith("/") && !trimmed.startsWith("//") ? trimmed : undefined;
}

/** Local audio playback only; no transport or message state is owned here. */
export function VoiceMessageRenderer({
  node,
  state,
  attachments,
}: NodeProps): ReactNode {
  const data = state ?? node.attrs.data;
  const index: VoiceMessageData["attachmentIndex"] | undefined =
    typeof data.attachmentIndex === "number" &&
    Number.isInteger(data.attachmentIndex) &&
    data.attachmentIndex >= 0
      ? data.attachmentIndex
      : 0;
  const attachment = attachments?.[index];
  const url = attachment?.type === "voice" ? playableVoiceUrl(attachment.url) : undefined;
  const meta =
    attachment?.meta && typeof attachment.meta === "object"
      ? (attachment.meta as Record<string, unknown>)
      : {};
  const duration =
    typeof meta.duration_ms === "number" && Number.isFinite(meta.duration_ms)
      ? Math.max(0, meta.duration_ms) / 1000
      : 0;
  const rawPeaks = Array.isArray(meta.waveform_peaks)
    ? meta.waveform_peaks
        .filter(
          (value): value is number =>
            typeof value === "number" && Number.isFinite(value),
        )
        .map((value) => Math.min(100, Math.max(0, value)))
    : [];
  const peaks = rawPeaks.length <= MAX_WAVEFORM_BARS
    ? rawPeaks
    : Array.from({ length: MAX_WAVEFORM_BARS }, (_, i) => rawPeaks[Math.floor((i * rawPeaks.length) / MAX_WAVEFORM_BARS)] ?? 0);
  return <VoicePlayer key={url ?? "inert"} url={url} duration={duration} peaks={peaks} node={node} />;
}

function VoicePlayer({ url, duration, peaks, node }: { url: string | undefined; duration: number; peaks: number[]; node: NodeProps["node"] }): ReactNode {
  const audio = useRef<HTMLAudioElement>(null);
  const [playing, setPlaying] = useState(false);
  const playAttempt = useRef(0);
  const [time, setTime] = useState(0);
  const [speed, setSpeed] = useState(1);
  useEffect(() => {
    const element = audio.current;
    return () => {
      playAttempt.current += 1;
      element?.pause();
    };
  }, [url]);
  useEffect(() => {
    if (audio.current) audio.current.playbackRate = speed;
  }, [speed, url]);
  if (!url)
    return (
      <p
        className="chatom-voice-message chatom-voice-message--inert"
        role="note"
      >
        {node.attrs.fallbackText}
      </p>
    );
  const progress =
    duration > 0 ? Math.min(100, Math.max(0, (time / duration) * 100)) : 0;
  function seek(value: number): void {
    if (!audio.current) return;
    audio.current.currentTime = Math.min(duration, Math.max(0, value));
    setTime(audio.current.currentTime);
  }
  async function toggle(): Promise<void> {
    const element = audio.current;
    if (!element) return;
    const attempt = ++playAttempt.current;
    if (playing) {
      element.pause();
      setPlaying(false);
      return;
    }
    // A second click can pause while the browser is still starting playback.
    setPlaying(true);
    try {
      await element.play();
    } catch {
      if (attempt === playAttempt.current) setPlaying(false);
    }
  }
  return (
    <div
      className="chatom-voice-message"
      data-ext={node.attrs.ext}
      role="group"
      aria-label="Voice message"
    >
      <audio
        ref={audio}
        src={url}
        preload="none"
        onTimeUpdate={() => { setTime(audio.current?.currentTime ?? 0); }}
        onEnded={() => {
          setPlaying(false);
          seek(0);
        }}
      />
      <button
        type="button"
        className="chatom-voice-message__play"
        aria-label={playing ? "Pause" : "Play"}
        aria-pressed={playing}
        onClick={() => void toggle()}
      >
        {playing ? "⏸" : "▶"}
      </button>
      <div className="chatom-voice-message__body">
        <div
          className="chatom-voice-message__waveform"
          role="slider"
          tabIndex={0}
          aria-label="Seek"
          aria-valuemin={0}
          aria-valuemax={100}
          aria-valuenow={Math.round(progress)}
          onPointerDown={(event) => {
            const bounds = event.currentTarget.getBoundingClientRect();
            if (bounds.width > 0)
              seek(((event.clientX - bounds.left) / bounds.width) * duration);
          }}
          onKeyDown={(event) => {
            if (
              ["ArrowLeft", "ArrowRight", "Home", "End"].includes(event.key)
            ) {
              event.preventDefault();
              seek(
                event.key === "Home"
                  ? 0
                  : event.key === "End"
                    ? duration
                    : time + (event.key === "ArrowRight" ? 5 : -5),
              );
            }
          }}
        >
          <span
            className="chatom-voice-message__progress"
            aria-hidden="true"
            style={{ width: `${String(progress)}%` }}
          />
          {(peaks.length ? peaks : Array<number>(32).fill(40)).map(
            (peak, i) => (
              <span
                key={i}
                className="chatom-voice-message__bar"
                aria-hidden="true"
                style={{ height: `${String(Math.max(8, peak))}%` }}
              />
            ),
          )}
        </div>
      </div>
      <span className="chatom-voice-message__duration">
        {Math.floor(duration / 60)}:
        {String(Math.floor(duration % 60)).padStart(2, "0")}
      </span>
      <button
        type="button"
        className="chatom-voice-message__speed"
        aria-label={`Playback speed ${String(speed)}x`}
        onClick={() => {
          const next = speed === 1 ? 1.5 : speed === 1.5 ? 2 : 1;
          setSpeed(next);
          if (audio.current) audio.current.playbackRate = next;
        }}
      >
        {speed}x
      </button>
    </div>
  );
}
