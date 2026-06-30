<script setup lang="ts">
/**
 * `MessageBody` (U4b) — renders a message's text with `@mention` highlighting.
 *
 * The body is parsed into text/mention SEGMENTS (see `mentions.ts`) and each
 * segment is rendered with text interpolation, so the body is always HTML-escaped
 * by Vue — there is no `v-html` and therefore no injection surface. A resolved
 * mention becomes a `<button>` chip that emits `mention-click` with the actor id;
 * an unresolved one is a non-interactive chip.
 *
 * A deleted message (`type === "deleted"`) renders a muted placeholder instead of
 * its (now-empty) body. Override the whole renderer via the `MessageBody` key.
 */
import { computed } from "vue";
import type { StoredMessage } from "@chatom/client";
import { parseMentions, type MentionResolver } from "./mentions.js";

const props = defineProps<{
  /** The message whose body to render. */
  message: StoredMessage;
  /** Optional handle → actor resolver for mention chips. */
  resolveMention?: MentionResolver | undefined;
}>();

const emit = defineEmits<{
  /** Fired when a resolved mention chip is clicked, with the actor id. */
  (event: "mention-click", userId: string): void;
}>();

const isDeleted = computed(() => props.message.type === "deleted");

const segments = computed(() =>
  parseMentions(props.message.body, props.resolveMention ?? {}),
);
</script>

<template>
  <span v-if="isDeleted" class="chatom-message__deleted">
    Message deleted
  </span>
  <span v-else class="chatom-message__body">
    <template v-for="(segment, i) in segments" :key="i">
      <button
        v-if="segment.kind === 'mention' && segment.userId !== undefined"
        type="button"
        class="chatom-mention chatom-mention--link"
        @click="emit('mention-click', segment.userId)"
      >{{ segment.label }}</button>
      <span
        v-else-if="segment.kind === 'mention'"
        class="chatom-mention"
      >{{ segment.label }}</span>
      <template v-else>{{ segment.text }}</template>
    </template>
  </span>
</template>
