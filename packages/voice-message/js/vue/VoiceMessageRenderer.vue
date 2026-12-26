<script setup lang="ts">
/**
 * `VoiceMessageRenderer` — the `@axiomasoft/chatom-voice-message/vue` renderer for a `chatom.voice-message`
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
import {
  PLACEHOLDER_BARS,
  SPEED_STEPS,
  formatDuration,
  resolveVoicePayload,
} from "../shared/voiceModel.js";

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

const payload = computed(() =>
  resolveVoicePayload(props.node, props.state, props.attachments),
);

const fallbackText = computed<string>(() => {
  const value = props.node.attrs.fallbackText;
  return typeof value === "string" ? value : "";
});
const attachment = computed<Attachment | null>(() => payload.value.attachment);
const hasPeaks = computed<boolean>(() => payload.value.peaks.length > 0);
const bars = computed<readonly number[]>(() =>
  hasPeaks.value ? payload.value.peaks : PLACEHOLDER_BARS,
);
const durationMs = computed<number>(() => payload.value.durationMs);
const durationLabel = computed<string>(() => formatDuration(durationMs.value));

// ── Playback state ──────────────────────────────────────────────────────────
// A single HTMLAudioElement, created lazily on first play; timeupdate → progress,
// ended → reset. Cleaned up (paused + listeners removed) on unmount.

const audio = ref<HTMLAudioElement | null>(null);
const playing = ref(false);
let playAttempt = 0;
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
  () => `${String(Math.round(progressFraction.value * 100))}%`,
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
  playAttempt += 1;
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
  const url = payload.value.url;
  if (url === undefined) {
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
  const attempt = ++playAttempt;
  if (playing.value) {
    el.pause();
    playing.value = false;
    return;
  }
  playing.value = true;
  try {
    await el.play();
  } catch {
    // A paused or replaced clip may reject after another start.
    if (attempt === playAttempt) playing.value = false;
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
const speedLabel = computed<string>(() => `${String(speed.value)}x`);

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
        />
        <span
          v-for="(peak, i) in bars"
          :key="i"
          class="chatom-voice-message__bar"
          data-testid="voice-bar"
          aria-hidden="true"
          :style="{ height: `${Math.max(8, peak)}%` }"
        />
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
    >
      {{ speedLabel }}
    </button>
  </div>

  <p
    v-else
    class="chatom-voice-message chatom-voice-message--inert"
    role="note"
  >
    {{ fallbackText }}
  </p>
</template>

<style src="../style.css"></style>
