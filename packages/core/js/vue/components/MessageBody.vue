<script setup lang="ts">
/**
 * `MessageBody` — renders a message's body.
 *
 * The canonical body is now a structured JSON document (`message.content`). When
 * present, it is rendered through `<ChatomContent>` — a node→component walker that
 * dispatches each node `type` to a renderer and falls through to `unknownNode`,
 * so an unknown/extension node never blanks or crashes. There is no `v-html`
 * anywhere on this path: every leaf renders via an auto-escaping component.
 *
 * BACK-COMPAT: when `content` is null/absent (older data, plain-string sends, or
 * an optimistic local message that only has `body`), we fall back to the original
 * plaintext renderer — `body` parsed into text/mention SEGMENTS, each rendered
 * with text interpolation (still no `v-html`). Both paths emit `mention-click`
 * with the mentioned ActorRef.
 *
 * A deleted message (`type === "deleted"`) renders a muted placeholder instead of
 * its (now-empty) body. Override the whole renderer via the `MessageBody` key.
 */
import { computed } from "vue";
import type { ActorRef, StoredMessage } from "@axiomasoft/chatom";
import { useI18n } from "../keys.js";
import { parseMentions, type MentionResolver } from "./mentions.js";
import ChatomContent from "../content/ChatomContent.vue";

const props = defineProps<{
  /** The message whose body to render. */
  message: StoredMessage;
  /** Optional handle → actor resolver for the plaintext-fallback mention chips. */
  resolveMention?: MentionResolver | undefined;
}>();

const emit = defineEmits</** Fired when a mention chip is clicked, with the mentioned actor. */
(event: "mention-click", actor: ActorRef) => void>();

const { t } = useI18n();
const isDeleted = computed(() => props.message.type === "deleted");

/** Render the document when present; otherwise fall back to plaintext segments. */
const hasDocument = computed(
  () =>
    props.message.content != null &&
    Array.isArray(props.message.content.content),
);

const segments = computed(() =>
  parseMentions(props.message.body, props.resolveMention ?? {}),
);
</script>

<template>
  <span
    v-if="isDeleted"
    class="chatom-message__deleted"
  >
    {{ t("messageDeleted", "Message deleted") }}
  </span>

  <!-- Document path — the canonical body, walked by ChatomContent. The resolved
       nodes[] companion + attachments[] flow in so an extension node renders
       its resolved state (overriding the node snapshot) and can read attachments. -->
  <ChatomContent
    v-else-if="hasDocument"
    class="chatom-message__body"
    :doc="message.content"
    :nodes="message.nodes"
    :attachments="message.attachments"
    :channel-id="message.channel_id"
    :message-id="message.id"
    @mention-click="emit('mention-click', $event)"
  />

  <!-- Back-compat plaintext path — body parsed into text/mention segments. -->
  <span
    v-else
    class="chatom-message__body"
  >
    <template
      v-for="(segment, i) in segments"
      :key="i"
    >
      <button
        v-if="segment.kind === 'mention' && segment.actor !== undefined"
        type="button"
        class="chatom-mention chatom-mention--link"
        @click="emit('mention-click', segment.actor)"
      >{{ segment.label }}</button>
      <span
        v-else-if="segment.kind === 'mention'"
        class="chatom-mention"
      >{{ segment.label }}</span>
      <template v-else>{{ segment.text }}</template>
    </template>
  </span>
</template>
