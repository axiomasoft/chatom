<script setup lang="ts">
/**
 * Playground voice-message demo (Slice 2c). Renders the seeded `chatom.voice-message`
 * message live through `@axiomasoft/chatom-voice-message/vue`'s `VoiceMessageRenderer` — a render-only inline
 * player (waveform + duration + seek + speed) over the message's `attachments[]`.
 *
 * Wiring (mirrors `PollDemo` / `CounterDemo`):
 *  - `provideExtensions(voiceExtensions)` registers `{ 'chatom.voice-message': VoiceMessageRenderer }`.
 *  - The seeded voice message's document (a single `chatom.voice-message` node referencing
 *    `attachments[0]`) is read from the mock db, then rendered through
 *    `ChatomContent`, which threads the message's `attachments[]` to the renderer.
 *  - The renderer resolves `attachments[attachmentIndex]` (a `voice` attachment),
 *    reads `meta.duration_ms` + `meta.waveform_peaks`, and plays the bundled OGG
 *    clip (`/voice-note.ogg`) locally through a single `HTMLAudioElement` — no
 *    server calls, plays offline.
 *
 * If the seeded message is somehow absent, the pane renders nothing.
 */
import { computed } from "vue";
import type { Attachment, MessageDocument } from "@axiomasoft/chatom";
import { ChatomContent, provideExtensions } from "@axiomasoft/chatom/vue";
import { voiceExtensions } from "@axiomasoft/chatom-voice-message/vue";
import type { MockChat } from "./mock.js";

const props = defineProps<{ mock: MockChat }>();

// Register the published voice renderer under `chatom.voice-message`.
provideExtensions(voiceExtensions);

const target = props.mock.voiceTarget();

/** The seeded voice message (its document + attachments), read from the mock db. */
const message = computed(() => {
  if (!target) {
    return undefined;
  }
  return props.mock.db.row(target.channelId)?.messages.find((m) => m.id === target.messageId);
});

const doc = computed<MessageDocument | undefined>(() => message.value?.content ?? undefined);
const attachments = computed<readonly Attachment[]>(() => message.value?.attachments ?? []);
</script>

<template>
  <section v-if="doc" class="voice-demo" data-testid="voice-demo">
    <h2 class="voice-demo__title">Voice message (Slice 2c · @axiomasoft/chatom-voice-message/vue)</h2>
    <p class="voice-demo__hint">
      A render-only inline player over the message's <code>attachments[]</code>:
      press play to hear the bundled clip, drag the waveform to seek, tap
      <code>1×</code> to change speed.
    </p>

    <ChatomContent
      :doc="doc"
      :attachments="attachments"
      :channel-id="target?.channelId"
      :message-id="target?.messageId"
    />
  </section>
</template>

<style>
.voice-demo {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-2, 0.5rem);
  padding: var(--chatom-spacing-3, 0.75rem);
  border: 1px dashed var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-md, 8px);
}

.voice-demo__title {
  margin: 0;
  font-size: var(--chatom-font-size-md, 1rem);
}

.voice-demo__hint {
  margin: 0;
  color: var(--chatom-color-text-muted, #666);
  font-size: var(--chatom-font-size-sm, 0.875rem);
}
</style>
