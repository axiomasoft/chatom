<script setup lang="ts">
/**
 * `VoiceMessageRenderer` (Slice 2b) — the `@axiomasoft/chatom-voice-message/vue` renderer for a `chatom.voice-message`
 * extension node. A RENDER-ONLY WhatsApp-style voice bubble: play/pause, a
 * waveform, a duration label, scrub-to-seek, and a 1x/1.5x/2x speed cycle. It
 * makes NO server calls — playback is a single local `HTMLAudioElement`.
 *
 * CONTRACT:
 *   - The node references a message attachment by index:
 *       `node.attrs.data = { attachmentIndex: number }`  (default 0).
 *   - The message's `attachments[]` is threaded in by `ChatomContent` as the
 *     `attachments` prop. The voice attachment = `attachments[attachmentIndex]`.
 *   - A voice `Attachment.meta` (UNKNOWN-typed on the wire) carries:
 *       `duration_ms: number`, `waveform_peaks: number[]` (each 0..100),
 *       `waveform_version: number`.
 *     Every field is NARROWED at runtime — a missing/malformed meta is tolerated.
 *
 * DEGRADE: if the attachment is absent / the index is out of range, the renderer
 * shows an INERT bubble with `node.attrs.fallbackText` and NEVER throws. If the
 * peaks are missing, a flat placeholder strip renders that is still playable.
 *
 * SAFETY: text interpolation only — no `v-html`. Theme strictly via `--chatom-*`
 * tokens (the same design tokens `@axiomasoft/chatom/vue` ships).
 */
import { computed, onBeforeUnmount, ref, watch } from "vue";
import type { Attachment, ChatomExtensionNode } from "@axiomasoft/chatom";

/** The number of bars a peak-less voice message renders as a flat placeholder. */
const PLACEHOLDER_BAR_COUNT = 32;

/** The speed steps the speed control cycles through, in order. */
const SPEED_STEPS = [1, 1.5, 2] as const;

const props = defineProps<{
  /** The extension node (carries `ext`, `instanceId`, `data`, `fallbackText`). */
  node: ChatomExtensionNode;
  /**
   * The RESOLVED instance data the walker passes (render-only kinds get their
   * `attrs.data` passthrough here). Unused for playback — kept to mirror the
   * renderer prop contract every extension receives.
   */
  state?: Record<string, unknown> | undefined;
  /** The owning message's channel id — threaded by ChatomContent. */
  channelId?: string | undefined;
  /** The owning message's message id — threaded by ChatomContent. */
  messageId?: string | undefined;
  /** This instance's id — threaded by ChatomContent; mirrors `node.attrs.instanceId`. */
  instanceId?: string | undefined;
  /**
   * The message's `attachments[]`, threaded by ChatomContent. The voice
   * attachment is `attachments[attachmentIndex]` (bounds-guarded).
   */
  attachments?: readonly Attachment[] | undefined;
}>();

/** The node `data` snapshot (`{ attachmentIndex }`), tolerating an absent object. */
const data = computed<Record<string, unknown>>(
  () => props.node.attrs?.data ?? props.state ?? {},
);

/** Which attachment this voice node points at (default 0, non-negative integer). */
const attachmentIndex = computed<number>(() => {
  const raw = data.value.attachmentIndex;
  if (typeof raw === "number" && Number.isInteger(raw) && raw >= 0) {
    return raw;
  }
  return 0;
});

/** The plaintext shown when the renderer degrades (never blank/crash). */
const fallbackText = computed<string>(() => {
  const value = props.node.attrs?.fallbackText;
  return typeof value === "string" ? value : "";
});

/**
 * The resolved voice attachment, or `null` when out of range / not a voice
 * attachment. Bounds-guarded — an absent list or bad index degrades to `null`.
 */
const attachment = computed<Attachment | null>(() => {
  const list = props.attachments;
  if (!Array.isArray(list)) {
    return null;
  }
  const found = list[attachmentIndex.value];
  if (found === undefined || found === null) {
    return null;
  }
  if (found.type !== "voice") {
    return null;
  }
  return found;
});

/** The attachment `meta`, narrowed to an object (`{}` when absent/non-object). */
const meta = computed<Record<string, unknown>>(() => {
  const raw = attachment.value?.meta;
  if (raw === null || raw === undefined || typeof raw !== "object") {
    return {};
  }
  return raw as Record<string, unknown>;
});

/**
 * The waveform peaks (each 0..100), defensively normalized: only finite numbers
 * survive, clamped into 0..100. A missing/non-array `waveform_peaks` yields `[]`.
 */
const peaks = computed<number[]>(() => {
  const raw = meta.value.waveform_peaks;
  if (!Array.isArray(raw)) {
    return [];
  }
  const result: number[] = [];
  for (const value of raw) {
    if (typeof value === "number" && Number.isFinite(value)) {
      result.push(Math.min(100, Math.max(0, value)));
    }
  }
  return result;
});

/** Whether we render real peaks or the flat placeholder strip. */
const hasPeaks = computed<boolean>(() => peaks.value.length > 0);

/**
 * The bars to render: the real normalized peaks, or a flat placeholder strip of
 * uniform low bars when no peaks are present (still playable).
 */
const bars = computed<number[]>(() =>
  hasPeaks.value
    ? peaks.value
    : Array.from({ length: PLACEHOLDER_BAR_COUNT }, () => 40),
);

/** The clip duration in milliseconds from meta, or `0` when absent/malformed. */
const durationMs = computed<number>(() => {
  const raw = meta.value.duration_ms;
  if (typeof raw === "number" && Number.isFinite(raw) && raw >= 0) {
    return raw;
  }
  return 0;
});

/** Format milliseconds as `m:ss` (e.g. 18342 → "0:18", 83000 → "1:23"). */
function formatDuration(ms: number): string {
  const totalSeconds = Math.floor(ms / 1000);
  const minutes = Math.floor(totalSeconds / 60);
  const seconds = totalSeconds % 60;
  return `${minutes}:${seconds.toString().padStart(2, "0")}`;
}

const durationLabel = computed<string>(() => formatDuration(durationMs.value));

// ── Playback state ──────────────────────────────────────────────────────────
// A single HTMLAudioElement, created lazily on first play; timeupdate → progress,
// ended → reset. Cleaned up (paused + listeners removed) on unmount.

const audio = ref<HTMLAudioElement | null>(null);
const playing = ref(false);
const currentTimeMs = ref(0);
const speedIndex = ref(0);

/** The active playback rate (1x / 1.5x / 2x). */
const speed = computed<number>(() => SPEED_STEPS[speedIndex.value] ?? 1);

/** The played fraction (0..1), guarding a zero/absent duration. */
const progressFraction = computed<number>(() => {
  const total = durationMs.value;
  if (total <= 0) {
    return 0;
  }
  return Math.min(1, Math.max(0, currentTimeMs.value / total));
});

/** The played-progress overlay width as a percentage string. */
const progressPercent = computed<string>(
  () => `${Math.round(progressFraction.value * 100)}%`,
);

function onTimeUpdate(): void {
  const el = audio.value;
  if (el) {
    currentTimeMs.value = el.currentTime * 1000;
  }
}

function onEnded(): void {
  playing.value = false;
  currentTimeMs.value = 0;
  const el = audio.value;
  if (el) {
    el.currentTime = 0;
  }
}

/** Detach listeners + pause the current element (idempotent). */
function teardownAudio(): void {
  const el = audio.value;
  if (!el) {
    return;
  }
  el.removeEventListener("timeupdate", onTimeUpdate);
  el.removeEventListener("ended", onEnded);
  el.pause();
}

/** Create the audio element for the resolved attachment url, wiring listeners. */
function ensureAudio(): HTMLAudioElement | null {
  if (audio.value) {
    return audio.value;
  }
  const url = attachment.value?.url;
  if (typeof url !== "string" || url.length === 0) {
    return null;
  }
  const el = new Audio(url);
  el.playbackRate = speed.value;
  el.addEventListener("timeupdate", onTimeUpdate);
  el.addEventListener("ended", onEnded);
  audio.value = el;
  return el;
}

async function togglePlay(): Promise<void> {
  const el = ensureAudio();
  if (!el) {
    return;
  }
  if (playing.value) {
    el.pause();
    playing.value = false;
    return;
  }
  playing.value = true;
  try {
    await el.play();
  } catch {
    // Autoplay/policy rejection — reflect the failed start, never throw.
    playing.value = false;
  }
}

/** Cycle the playback speed 1x → 1.5x → 2x → 1x and apply it to the element. */
function cycleSpeed(): void {
  speedIndex.value = (speedIndex.value + 1) % SPEED_STEPS.length;
  const el = audio.value;
  if (el) {
    el.playbackRate = speed.value;
  }
}

/** Seek to a fraction (0..1) of the clip: set currentTime + refresh progress. */
function seekToFraction(fraction: number): void {
  const clamped = Math.min(1, Math.max(0, fraction));
  const total = durationMs.value;
  if (total <= 0) {
    return;
  }
  const el = ensureAudio();
  const seconds = (clamped * total) / 1000;
  currentTimeMs.value = clamped * total;
  if (el) {
    el.currentTime = seconds;
  }
}

const waveform = ref<HTMLElement | null>(null);
const dragging = ref(false);

/** Map a pointer's clientX over the waveform box to a 0..1 fraction. */
function fractionFromPointer(clientX: number): number {
  const box = waveform.value?.getBoundingClientRect();
  if (!box || box.width <= 0) {
    return 0;
  }
  return (clientX - box.left) / box.width;
}

function onWaveformPointerDown(event: PointerEvent): void {
  dragging.value = true;
  seekToFraction(fractionFromPointer(event.clientX));
}

function onWaveformPointerMove(event: PointerEvent): void {
  if (!dragging.value) {
    return;
  }
  seekToFraction(fractionFromPointer(event.clientX));
}

function endDrag(): void {
  dragging.value = false;
}

/** Keyboard scrubbing on the slider: arrows nudge by ~5%, Home/End jump to ends. */
function onScrubberKeydown(event: KeyboardEvent): void {
  const step = 0.05;
  const current = progressFraction.value;
  switch (event.key) {
    case "ArrowRight":
    case "ArrowUp":
      event.preventDefault();
      seekToFraction(current + step);
      break;
    case "ArrowLeft":
    case "ArrowDown":
      event.preventDefault();
      seekToFraction(current - step);
      break;
    case "Home":
      event.preventDefault();
      seekToFraction(0);
      break;
    case "End":
      event.preventDefault();
      seekToFraction(1);
      break;
    default:
      break;
  }
}

/** The scrubber's `aria-valuenow` — the played percentage as an integer 0..100. */
const ariaValueNow = computed<number>(() =>
  Math.round(progressFraction.value * 100),
);

const playLabel = computed<string>(() => (playing.value ? "Pause" : "Play"));
const speedLabel = computed<string>(() => `${speed.value}x`);

// If the attachment (and thus the url) changes, drop the stale element so the
// next play rebuilds it against the new source.
watch(
  () => attachment.value?.url,
  () => {
    teardownAudio();
    audio.value = null;
    playing.value = false;
    currentTimeMs.value = 0;
  },
);

onBeforeUnmount(() => {
  teardownAudio();
  audio.value = null;
});
</script>

<template>
  <div
    v-if="attachment"
    class="chatom-voice-message"
    :data-ext="node.attrs?.ext"
    role="group"
    aria-label="Voice message"
  >
    <button
      type="button"
      class="chatom-voice-message__play"
      data-testid="voice-play"
      :aria-label="playLabel"
      :aria-pressed="playing"
      @click="togglePlay"
    >
      <span aria-hidden="true">{{ playing ? "⏸" : "▶" }}</span>
    </button>

    <div class="chatom-voice-message__body">
      <div
        ref="waveform"
        class="chatom-voice-message__waveform"
        data-testid="voice-waveform"
        role="slider"
        tabindex="0"
        aria-label="Seek"
        aria-valuemin="0"
        aria-valuemax="100"
        :aria-valuenow="ariaValueNow"
        :aria-valuetext="`${ariaValueNow}%`"
        :class="{ 'chatom-voice-message__waveform--placeholder': !hasPeaks }"
        @pointerdown="onWaveformPointerDown"
        @pointermove="onWaveformPointerMove"
        @pointerup="endDrag"
        @pointerleave="endDrag"
        @keydown="onScrubberKeydown"
      >
        <span
          class="chatom-voice-message__progress"
          data-testid="voice-progress"
          aria-hidden="true"
          :style="{ width: progressPercent }"
        ></span>
        <span
          v-for="(peak, i) in bars"
          :key="i"
          class="chatom-voice-message__bar"
          data-testid="voice-bar"
          aria-hidden="true"
          :style="{ height: `${Math.max(8, peak)}%` }"
        ></span>
      </div>
    </div>

    <span
      class="chatom-voice-message__duration"
      data-testid="voice-duration"
      aria-hidden="true"
    >{{ durationLabel }}</span>

    <button
      type="button"
      class="chatom-voice-message__speed"
      data-testid="voice-speed"
      :aria-label="`Playback speed ${speedLabel}`"
      @click="cycleSpeed"
    >{{ speedLabel }}</button>
  </div>

  <p v-else class="chatom-voice-message chatom-voice-message--inert" role="note">
    {{ fallbackText }}
  </p>
</template>

<style>
.chatom-voice-message {
  display: flex;
  align-items: center;
  gap: var(--chatom-spacing-2, 0.5rem);
  padding: var(--chatom-spacing-2, 0.5rem) var(--chatom-spacing-3, 0.75rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-pill, 999px);
  background: var(--chatom-color-surface, #fff);
  color: var(--chatom-color-text, #111);
  max-inline-size: 22rem;
}

.chatom-voice-message--inert {
  border-radius: var(--chatom-radius-md, 8px);
  color: var(--chatom-color-text-muted, #666);
  font-size: var(--chatom-font-size-sm, 0.875rem);
  margin: 0;
}

.chatom-voice-message__play {
  flex: none;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  inline-size: 2.25rem;
  block-size: 2.25rem;
  border: none;
  border-radius: 50%;
  background: var(--chatom-color-primary, #2563eb);
  color: var(--chatom-color-on-primary, #fff);
  font-size: var(--chatom-font-size-sm, 0.875rem);
  cursor: pointer;
}

.chatom-voice-message__play:focus-visible,
.chatom-voice-message__speed:focus-visible,
.chatom-voice-message__waveform:focus-visible {
  outline: 2px solid var(--chatom-color-primary, #2563eb);
  outline-offset: 2px;
}

.chatom-voice-message__body {
  flex: 1 1 auto;
  min-inline-size: 0;
}

.chatom-voice-message__waveform {
  position: relative;
  display: flex;
  align-items: center;
  gap: 2px;
  block-size: 2rem;
  cursor: pointer;
  overflow: hidden;
}

.chatom-voice-message__bar {
  position: relative;
  z-index: 1;
  flex: 1 1 0;
  min-inline-size: 2px;
  border-radius: var(--chatom-radius-pill, 999px);
  background: var(--chatom-color-border, #ccc);
}

.chatom-voice-message__waveform--placeholder .chatom-voice-message__bar {
  opacity: 0.6;
}

.chatom-voice-message__progress {
  position: absolute;
  inset-block: 0;
  inset-inline-start: 0;
  z-index: 0;
  background: var(--chatom-color-primary, #2563eb);
  opacity: 0.18;
  pointer-events: none;
  transition: width 0.1s linear;
}

.chatom-voice-message__duration {
  flex: none;
  color: var(--chatom-color-text-muted, #666);
  font-size: var(--chatom-font-size-xs, 0.75rem);
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.chatom-voice-message__speed {
  flex: none;
  padding: var(--chatom-spacing-1, 0.25rem) var(--chatom-spacing-2, 0.5rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 4px);
  background: var(--chatom-color-surface, #fff);
  color: var(--chatom-color-text-muted, #666);
  font: inherit;
  font-size: var(--chatom-font-size-xs, 0.75rem);
  font-variant-numeric: tabular-nums;
  cursor: pointer;
}

.chatom-voice-message__speed:hover {
  background: var(--chatom-color-surface-hover, #f3f4f6);
}
</style>
