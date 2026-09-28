<script setup lang="ts">
/**
 * Playground end-to-end poll demo (Slice 7c). The HEADLINE of the message-extensions
 * work: a real `@axiomasoft/chatom-poll/vue` `PollRenderer` driving the full interactive vote
 * round-trip against the in-memory mock, for BOTH a single-select and a multiselect
 * poll, plus a render-only `chatom.map` card.
 *
 * Wiring (mirrors `CounterDemo`):
 *  - `provideExtensions({ 'chatom.poll': PollRenderer, 'chatom.map': MapRenderer })`
 *    registers the published poll renderer + the playground-only render-only map.
 *  - Each poll renders through `ChatomContent`, which threads `(channelId,
 *    messageId, instanceId)` so the renderer's `useExtensionAction(instanceId)`
 *    resolves its action target with no host shim.
 *  - The resolved aggregate `extensions[]` is read LIVE from the store (via
 *    `useMessages`), so an optimistic vote, the REST reconcile and a foreign
 *    `extension.updated` all flow to the bars.
 *
 * Click an option → optimistic bar grows → POSTs `vote` → the mock recomputes
 * tallies, responds `{ instanceId, tallies, totalVotes, voted }` (the actor's own
 * vote highlights), and echoes an actor-tagged `extension.updated` (deduped by
 * idempotency_key). "Other voter" emits a FOREIGN `extension.updated` that bumps a
 * tally live, proving multi-client convergence.
 */
import { computed, onMounted, ref } from "vue";
import type { ChatomDocument, MessageExtension } from "@axiomasoft/chatom";
import { ChatomContent, provideExtensions, useChatom, useMessages } from "@axiomasoft/chatom/vue";
import { PollRenderer } from "@axiomasoft/chatom-poll/vue";
import MapRenderer from "./MapRenderer.vue";
import type { MockChat } from "./mock.js";
import { POLL_SINGLE_CONFIG, POLL_MULTI_CONFIG } from "./mock.js";

const props = defineProps<{ mock: MockChat }>();

const SINGLE_INSTANCE = "demo-poll-single-1";
const MULTI_INSTANCE = "demo-poll-multi-1";

// Register the published poll renderer + the playground-only render-only map.
provideExtensions({
  "chatom.poll": PollRenderer,
  "chatom.map": MapRenderer,
});

const chat = useChatom();

const singleTarget = props.mock.pollTarget(SINGLE_INSTANCE);
const multiTarget = props.mock.pollTarget(MULTI_INSTANCE);

// Both polls live on the same seeded (rich-demo) message, so one channel/message
// drives both. Fall back to empty ids when the target is somehow absent.
const channelId = ref(singleTarget?.channelId ?? multiTarget?.channelId ?? "");
const messageId = ref(singleTarget?.messageId ?? multiTarget?.messageId ?? "");

/** A doc with a single `chatom.poll` extension node carrying the given config. */
function pollDoc(
  instanceId: string,
  config: Record<string, unknown>,
  fallbackText: string,
): ChatomDocument {
  return {
    schemaVersion: 1,
    type: "doc",
    content: [
      {
        type: "extension",
        attrs: {
          ext: "chatom.poll",
          instanceId,
          version: 1,
          data: config,
          fallbackText,
        },
      } as never,
    ],
  };
}

const singleDoc = computed<ChatomDocument>(() =>
  pollDoc(SINGLE_INSTANCE, { ...POLL_SINGLE_CONFIG }, "📊 Lunch on Friday?"),
);
const multiDoc = computed<ChatomDocument>(() =>
  pollDoc(MULTI_INSTANCE, { ...POLL_MULTI_CONFIG }, "📊 Which days work?"),
);

// A render-only `chatom.map` document (no aggregate, no action — the cheap tier).
const mapDoc = computed<ChatomDocument>(() => ({
  schemaVersion: 1,
  type: "doc",
  content: [
    {
      type: "extension",
      attrs: {
        ext: "chatom.map",
        instanceId: "demo-map-1",
        version: 1,
        data: {
          lat: 48.8584,
          lng: 2.2945,
          zoom: 15,
          label: "Eiffel Tower",
          tileUrl: "https://picsum.photos/seed/eiffel/280/140",
        },
        fallbackText: "📍 Eiffel Tower (48.8584, 2.2945)",
      },
    } as never,
  ],
}));

// The live resolved extensions[] for the target message (kept fresh from the
// store), handed to ChatomContent so useExtensionState resolves each poll aggregate.
const messages = useMessages(() => channelId.value);
const extensions = computed<readonly MessageExtension[]>(() => {
  const message = messages.messages.value.find((m) => m.id === messageId.value);
  return message?.extensions ?? [];
});

onMounted(() => {
  if (channelId.value) {
    void chat.channel(channelId.value).watch();
  }
});

function otherVoterSingle(): void {
  props.mock.voteOtherActor(SINGLE_INSTANCE, "sushi");
}
function otherVoterMulti(): void {
  props.mock.voteOtherActor(MULTI_INSTANCE, "wed");
}
</script>

<template>
  <section class="poll-demo" data-testid="poll-demo">
    <h2 class="poll-demo__title">Interactive poll (Slice 7c · @axiomasoft/chatom-poll/vue)</h2>
    <p class="poll-demo__hint">
      Click an option: optimistic bar → POST <code>vote</code> → reconcile from
      <code>{{ "{ tallies, totalVotes, voted }" }}</code> (your choice highlights).
      “Other voter” emits a foreign <code>extension.updated</code> that bumps a tally
      live.
    </p>

    <div class="poll-demo__grid">
      <div class="poll-demo__col" data-testid="poll-single">
        <span class="poll-demo__col-title">Single-select</span>
        <ChatomContent
          :doc="singleDoc"
          :extensions="extensions"
          :channel-id="channelId"
          :message-id="messageId"
        />
        <button
          type="button"
          class="poll-demo__other"
          data-testid="poll-other-single"
          @click="otherVoterSingle"
        >
          ⇪ Other voter → Sushi
        </button>
      </div>

      <div class="poll-demo__col" data-testid="poll-multi">
        <span class="poll-demo__col-title">Multiselect</span>
        <ChatomContent
          :doc="multiDoc"
          :extensions="extensions"
          :channel-id="channelId"
          :message-id="messageId"
        />
        <button
          type="button"
          class="poll-demo__other"
          data-testid="poll-other-multi"
          @click="otherVoterMulti"
        >
          ⇪ Other voter → Wednesday
        </button>
      </div>
    </div>

    <div class="poll-demo__col" data-testid="map-demo">
      <span class="poll-demo__col-title">Render-only (chatom.map)</span>
      <ChatomContent :doc="mapDoc" />
    </div>
  </section>
</template>

<style>
.poll-demo {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-2, 0.5rem);
  padding: var(--chatom-spacing-3, 0.75rem);
  border: 1px dashed var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-md, 8px);
}

.poll-demo__title {
  margin: 0;
  font-size: var(--chatom-font-size-md, 1rem);
}

.poll-demo__hint {
  margin: 0;
  color: var(--chatom-color-text-muted, #666);
  font-size: var(--chatom-font-size-sm, 0.875rem);
}

.poll-demo__grid {
  display: flex;
  flex-wrap: wrap;
  gap: var(--chatom-spacing-3, 0.75rem);
}

.poll-demo__col {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-2, 0.5rem);
}

.poll-demo__col-title {
  color: var(--chatom-color-text-subtle, #888);
  font-size: var(--chatom-font-size-xs, 0.75rem);
  text-transform: uppercase;
  letter-spacing: 0.04em;
}

.poll-demo__other {
  align-self: flex-start;
  padding: 0.2rem 0.6rem;
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 4px);
  background: var(--chatom-color-surface, #fff);
  font: inherit;
  cursor: pointer;
}
</style>
