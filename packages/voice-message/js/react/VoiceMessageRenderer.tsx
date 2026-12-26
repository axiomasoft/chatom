import { useEffect, useRef, useState, type ReactNode } from "react";
import type { NodeProps } from "@axiomasoft/chatom/react";
import { PLACEHOLDER_BARS, SPEED_STEPS, formatDuration, resolveVoicePayload } from "../shared/voiceModel.js";
import "./style.css";

/** Local audio playback only; no transport or message state is owned here. */
export function VoiceMessageRenderer({ node, state, attachments }: NodeProps): ReactNode {
  const { url, durationMs, peaks } = resolveVoicePayload(node, state, attachments);
  return <VoicePlayer key={url ?? "inert"} url={url} durationMs={durationMs} peaks={peaks} node={node} />;
}

function VoicePlayer({ url, durationMs, peaks, node }: { url: string | undefined; durationMs: number; peaks: number[]; node: NodeProps["node"] }): ReactNode {
  const duration = durationMs / 1000;
  const audio = useRef<HTMLAudioElement>(null);
  const [playing, setPlaying] = useState(false);
  const playAttempt = useRef(0);
  const [time, setTime] = useState(0);
  const [speedIndex, setSpeedIndex] = useState(0);
  const speed = SPEED_STEPS[speedIndex] ?? 1;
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
  if (!url) return <p className="chatom-voice-message chatom-voice-message--inert" role="note">{node.attrs.fallbackText}</p>;
  const progress = duration > 0 ? Math.min(100, Math.max(0, (time / duration) * 100)) : 0;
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
    <div className="chatom-voice-message" data-ext={node.attrs.ext} role="group" aria-label="Voice message">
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
      <button type="button" className="chatom-voice-message__play" aria-label={playing ? "Pause" : "Play"} aria-pressed={playing} onClick={() => void toggle()}>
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
            if (bounds.width > 0) seek(((event.clientX - bounds.left) / bounds.width) * duration);
          }}
          onKeyDown={(event) => {
            if (["ArrowLeft", "ArrowRight", "Home", "End"].includes(event.key)) {
              event.preventDefault();
              seek(event.key === "Home" ? 0 : event.key === "End" ? duration : time + (event.key === "ArrowRight" ? 5 : -5));
            }
          }}
        >
          <span className="chatom-voice-message__progress" aria-hidden="true" style={{ width: `${String(progress)}%` }} />
          {(peaks.length ? peaks : PLACEHOLDER_BARS).map((peak, i) => (
            <span key={i} className="chatom-voice-message__bar" aria-hidden="true" style={{ height: `${String(Math.max(8, peak))}%` }} />
          ))}
        </div>
      </div>
      <span className="chatom-voice-message__duration">{formatDuration(durationMs)}</span>
      <button
        type="button"
        className="chatom-voice-message__speed"
        aria-label={`Playback speed ${String(speed)}x`}
        onClick={() => {
          const nextIndex = (speedIndex + 1) % SPEED_STEPS.length;
          const next = SPEED_STEPS[nextIndex] ?? 1;
          setSpeedIndex(nextIndex);
          if (audio.current) audio.current.playbackRate = next;
        }}
      >
        {speed}x
      </button>
    </div>
  );
}
