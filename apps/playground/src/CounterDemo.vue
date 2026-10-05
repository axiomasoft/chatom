<script setup lang="ts">
/**
 * Playground-only stateful-extension demo (Slice 6b → 7b). Renders the
 * `test.counter` extension node through `ChatomContent`, registering a
 * playground-only `CounterRenderer` via
 * `provideExtensions({ 'test.counter': CounterRenderer })` (NOT shipped in
 * @axiomasoft/chatom/vue).
 *
 * Slice 7b — the message context `(channelId, messageId)` is now THREADED by
 * `ChatomContent` itself via the `:channel-id`/`:message-id` props (and the matching
 * `injectMessageContext()` seam), so the renderer dispatches its action with no
 * host shim. The previous playground-only `counterContext` provide/inject is gone.
 *
 * Proves the interactive round-trip VISUALLY: clicking "+1" flips the count
 * optimistically, POSTs to the action endpoint (the mock returns the actor's
 * projected state and emits an actor-tagged `extension.updated` echo carrying the
 * same idempotency_key), reconciles from the projected state, and dedups the
 * actor's own echo — so the count never double-applies. A "simulate other actor"
 * button emits a foreign `extension.updated` (different key) that DOES apply,
 * showing the live aggregate moving.
 */
import { computed, onMounted, ref } from "vue";
import type { MessageDocument } from "@axiomasoft/chatom";
import { ChatomContent, provideExtensions, useChatom, useMessages } from "@axiomasoft/chatom/vue";
import CounterRenderer from "./CounterRenderer.vue";
import type { MockChat } from "./mock.js";
import { mockEvent } from "./mockWire.js";

const props = defineProps<{ mock: MockChat }>();

const target = props.mock.counterTarget();
const channelId = ref(target?.channelId ?? "");
const messageId = ref(target?.messageId ?? "");
const instanceId = target?.instanceId ?? "demo-counter-1";

// Register the playground-only renderer for the test.counter slug. The message
// context the renderer needs is threaded by ChatomContent (see template below).
provideExtensions({ "test.counter": CounterRenderer });

const chat = useChatom();

// The counter document: a single test.counter extension node.
const doc = computed<MessageDocument>(() => ({
  schemaVersion: 1,
  type: "doc",
  content: [
    {
      type: "extension",
      attrs: {
        ext: "test.counter",
        instanceId,
        version: 1,
        data: { count: 0, label: "Increment me" },
        fallbackText: "🔢 Counter",
      },
    } as never,
  ],
}));

// Watch the channel so the action endpoint's extension.updated echo reaches the
// store (the realtime subscription must exist), and so the resolved nodes[]
// for our target message is loaded into the store.
const messages = useMessages(() => channelId.value);

// The resolved nodes[] companion for the target message (kept live from the
// store), handed to ChatomContent so useExtensionState resolves the count.
const nodes = computed(() => {
  const message = messages.messages.value.find((m) => m.id === messageId.value);
  return message?.nodes ?? [];
});

onMounted(() => {
  if (channelId.value) {
    void chat.channel(channelId.value).watch();
  }
});

/** Simulate ANOTHER actor incrementing (a foreign echo that DOES apply). */
function simulateOtherActor(): void {
  if (!channelId.value || !messageId.value) {
    return;
  }
  const next = props.mock.db.bumpCounter(messageId.value, instanceId);
  if (!next) {
    return;
  }
  // Emit a foreign extension.updated (different idempotency_key) through the
  // chat's per-channel applyEvent escape hatch — the same store path a real
  // broadcast takes. It is NOT deduped (a foreign key), so the aggregate moves
  // live on this client.
  const actor = { type: "user", id: "u-anna" };
  props.mock.chat.channel(channelId.value).applyEvent("extension.updated", mockEvent(channelId.value, "chatom.extension.updated", {
    message_id: messageId.value,
    channel_id: channelId.value,
    instance_id: instanceId,
    type: "test.counter",
    version: next.version,
    data: next.data,
    actor,
    idempotency_key: `foreign-${next.version}`,
  }, actor));
}
</script>

<template>
  <section class="counter-demo" data-testid="counter-demo">
    <h2 class="counter-demo__title">Stateful extension (Slice 6b)</h2>
    <p class="counter-demo__hint">
      Click <strong>+1</strong>: optimistic flip → POST → reconcile (own echo
      deduped). “Other actor” emits a foreign <code>extension.updated</code> that
      applies live.
    </p>
    <ChatomContent
      :doc="doc"
      :nodes="nodes"
      :channel-id="channelId"
      :message-id="messageId"
    />
    <button
      type="button"
      class="counter-demo__other"
      data-testid="counter-other-actor"
      @click="simulateOtherActor"
    >
      ⇪ Other actor +1
    </button>
  </section>
</template>

<style>
.counter-demo {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-2, 0.5rem);
  padding: var(--chatom-spacing-3, 0.75rem);
  border: 1px dashed var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-md, 8px);
}

.counter-demo__title {
  margin: 0;
  font-size: var(--chatom-font-size-md, 1rem);
}

.counter-demo__hint {
  margin: 0;
  color: var(--chatom-color-text-muted, #666);
  font-size: var(--chatom-font-size-sm, 0.875rem);
}

.counter-demo__other {
  align-self: flex-start;
  padding: 0.2rem 0.6rem;
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 4px);
  background: var(--chatom-color-surface, #fff);
  font: inherit;
  cursor: pointer;
}
</style>
