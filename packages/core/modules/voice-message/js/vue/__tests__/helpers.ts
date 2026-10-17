/**
 * Test harness for `@axiomasoft/chatom/voice-message/vue`. happy-dom ships no real audio pipeline, so we
 * install a tiny `Audio` stub that records `play`/`pause` calls, exposes
 * `currentTime`/`playbackRate`/`duration`, and lets a test dispatch the
 * `timeupdate`/`ended` events the renderer listens for. The renderer is
 * render-only (no transport), so tests assert component STATE + audio calls, not
 * real decoding.
 */

import type { Attachment, MessageDocument } from "@axiomasoft/chatom";

/** A recorded stub audio element the renderer drives. */
export class StubAudio {
  public src: string;
  public currentTime = 0;
  public playbackRate = 1;
  public duration = 0;
  public paused = true;
  public readonly playCalls: number[] = [];
  public readonly pauseCalls: number[] = [];

  private readonly listeners = new Map<string, Set<() => void>>();

  constructor(src = "") {
    this.src = src;
    StubAudio.instances.push(this);
  }

  /** Every element the renderer created this test — the last one is the live one. */
  static instances: StubAudio[] = [];

  static reset(): void {
    StubAudio.instances = [];
  }

  static get last(): StubAudio | undefined {
    return StubAudio.instances[StubAudio.instances.length - 1];
  }

  play(): Promise<void> {
    this.paused = false;
    this.playCalls.push(this.currentTime);
    return Promise.resolve();
  }

  pause(): void {
    this.paused = true;
    this.pauseCalls.push(this.currentTime);
  }

  addEventListener(type: string, cb: () => void): void {
    if (!this.listeners.has(type)) {
      this.listeners.set(type, new Set());
    }
    required(this.listeners.get(type)).add(cb);
  }

  removeEventListener(type: string, cb: () => void): void {
    this.listeners.get(type)?.delete(cb);
  }

  /** Fire a stubbed event (e.g. after moving `currentTime`) at the renderer. */
  fire(type: string): void {
    for (const cb of this.listeners.get(type) ?? []) {
      cb();
    }
  }
}

/** Install the `Audio`/`HTMLAudioElement` stub on globalThis; returns a restorer. */
export function installAudioStub(): () => void {
  StubAudio.reset();
  const g = globalThis as Record<string, unknown>;
  const prevAudio = g.Audio;
  const prevHtml = g.HTMLAudioElement;
  g.Audio = StubAudio;
  g.HTMLAudioElement = StubAudio;
  return () => {
    g.Audio = prevAudio;
    g.HTMLAudioElement = prevHtml;
    StubAudio.reset();
  };
}

/** A voice `Attachment` with narrowable meta; override what a test needs. */
export function voiceAttachment(
  over: Partial<Attachment> & { meta?: Record<string, unknown> | null } = {},
): Attachment {
  return {
    type: "voice",
    url: "https://cdn.test/voice/clip.ogg",
    size_bytes: 1024,
    name: null,
    meta: { duration_ms: 18342, waveform_peaks: [10, 50, 90, 30], waveform_version: 1 },
    ...over,
  };
}

/** A doc with one `chatom.voice-message` extension node pointing at `attachmentIndex`. */
export function voiceDoc(
  attachmentIndex = 0,
  fallbackText = "🎤 Voice message",
): MessageDocument {
  return {
    schemaVersion: 1,
    type: "doc",
    content: [
      {
        type: "extension",
        attrs: {
          ext: "chatom.voice-message",
          instanceId: "voice-1",
          version: 1,
          data: { attachmentIndex },
          fallbackText,
        },
      },
    ],
  };
}

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
