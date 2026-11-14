<script setup lang="ts">
/**
 * `MessageList` — renders the channel's
 * messages from `useMessages`, keyed by id. The store keeps messages
 * newest-first; we render oldest-at-top (chat convention) by reversing for
 * display only. A `loadMore` trigger pulls the next older page; the list
 * auto-scrolls to the bottom when new messages arrive at the end.
 *
 * It enriches the rendered rows with chat affordances computed here (not in the
 * store): per-day date dividers, author grouping (consecutive messages from the
 * same sender), and an `own`/other split derived from the acting actor identifier on the
 * chat facade. None of this changes the public store/composable contract.
 *
 * Customization: `#message` slot overrides a row (receives `{ message, retry }`);
 * `#load-more` and `#empty` slots cover those affordances. `retry` is re-emitted
 * so a parent can wire it to `useSendMessage().retry`.
 */
import { computed, nextTick, ref, watch, type Component } from "vue";
import type { ActorRef, StoredMessage } from "@axiomasoft/chatom";
import { useMessages } from "../composables/useMessages.js";
import { useChatom } from "../composables/useChatom.js";
import type { MentionResolver } from "./mentions.js";
import { resolveComponent, useComponents } from "./registry.js";
import DefaultMessageItem from "./MessageItem.vue";

const props = defineProps<{
  /** The channel whose history to render. */
  channelId: string;
  /** Map an author id → display name for the default message row. */
  nameFor?: ((userId: string, actor: ActorRef) => string | undefined) | undefined;
  /** Map an author id → avatar url for the default message row. */
  avatarFor?: ((userId: string, actor: ActorRef) => string | null | undefined) | undefined;
  /** Handle → actor resolver passed to the message body for `@mention` chips. */
  resolveMention?: MentionResolver | undefined;
}>();

const emit = defineEmits<{
  /** Re-emitted from a message row when its failed-retry is invoked. */
  (event: "retry", localId: string): void;
  /** Re-emitted from a message row when a mention chip is clicked, with the mentioned actor. */
  (event: "mention-click", actor: ActorRef): void;
}>();

// The message row is a registry override point (`Message`).
const registry = useComponents();
const MessageComponent = computed<Component>(() =>
  resolveComponent(registry, "Message", DefaultMessageItem),
);

const chat = useChatom();
const { messages, loading, hasMore, loadMore } = useMessages(
  () => props.channelId,
);

/** A display row: either a message (with derived flags) or a date divider. */
interface MessageRow {
  kind: "message";
  message: StoredMessage;
  own: boolean;
  grouped: boolean;
}
interface DividerRow {
  kind: "divider";
  key: string;
  label: string;
}
type Row = MessageRow | DividerRow;

/** `YYYY-MM-DD` bucket for a message's day (local), or `""` when unknown. */
function dayKey(iso: string | null): string {
  if (!iso) {
    return "";
  }
  const ms = Date.parse(iso);
  if (Number.isNaN(ms)) {
    return "";
  }
  const d = new Date(ms);
  return `${String(d.getFullYear())}-${String(d.getMonth())}-${String(d.getDate())}`;
}

/** A friendly day label (Today / Yesterday / locale date). */
function dayLabel(iso: string): string {
  const ms = Date.parse(iso);
  const d = new Date(ms);
  const today = new Date();
  const yesterday = new Date(today);
  yesterday.setDate(today.getDate() - 1);
  if (dayKey(iso) === dayKey(today.toISOString())) {
    return "Today";
  }
  if (dayKey(iso) === dayKey(yesterday.toISOString())) {
    return "Yesterday";
  }
  return d.toLocaleDateString([], {
    day: "numeric",
    month: "short",
    year: "numeric",
  });
}

// Store order is newest-first; display oldest-first and weave in dividers +
// grouping/ownership flags for display.
const rows = computed<Row[]>(() => {
  const ordered = [...messages.value].reverse();
  const me = chat.effectiveUserId;
  const out: Row[] = [];
  let prevDay = "";
  let prevSender: string | null = null;

  for (const message of ordered) {
    const day = dayKey(message.created_at);
    if (day !== "" && day !== prevDay) {
      out.push({
        kind: "divider",
        key: `divider-${day}`,
        label: dayLabel(required(message.created_at)),
      });
      prevSender = null;
    }
    prevDay = day;

    const senderKey = `${message.sender.type}:${message.sender.id}`;
    const own = me !== undefined && message.sender.type === "user" && message.sender.id === me;
    const grouped = senderKey === prevSender;
    prevSender = senderKey;

    out.push({ kind: "message", message, own, grouped });
  }
  return out;
});

const isEmpty = computed(() => messages.value.length === 0 && !loading.value);

const scroller = ref<HTMLElement | null>(null);

watch(
  () => [messages.value.length, messages.value[0]?.id] as const,
  async ([, newest], previous) => {
    const el = scroller.value;
    const beforeHeight = el?.scrollHeight ?? 0;
    const beforeTop = el?.scrollTop ?? 0;
    const nearBottom = el === null || beforeHeight - beforeTop - el.clientHeight < 80;
    await nextTick();
    const node = scroller.value;
    if (node === null) {
      return;
    }
    const newestChanged = newest !== previous[1];
    if (newestChanged && nearBottom) {
      node.scrollTop = node.scrollHeight;
      return;
    }
    if (!newestChanged) {
      node.scrollTop = beforeTop + node.scrollHeight - beforeHeight;
    }
  },
);

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
</script>

<template>
  <div
    ref="scroller"
    class="chatom-message-list"
    data-testid="message-list"
  >
    <div
      v-if="hasMore"
      class="chatom-message-list__load-more"
    >
      <slot
        name="load-more"
        :load-more="loadMore"
        :loading="loading"
      >
        <button
          type="button"
          :disabled="loading"
          @click="loadMore"
        >
          Load older messages
        </button>
      </slot>
    </div>

    <slot
      v-if="isEmpty"
      name="empty"
    >
      <div class="chatom-message-list__empty">
        No messages yet.
      </div>
    </slot>

    <template
      v-for="row in rows"
      :key="row.kind === 'divider' ? row.key : row.message.id"
    >
      <div
        v-if="row.kind === 'divider'"
        class="chatom-date-divider"
      >
        {{ row.label }}
      </div>
      <slot
        v-else
        name="message"
        :message="row.message"
        :own="row.own"
        :grouped="row.grouped"
        :retry="(localId: string) => emit('retry', localId)"
      >
        <component
          :is="MessageComponent"
          :message="row.message"
          :own="row.own"
          :grouped="row.grouped"
          :author-name="nameFor?.(row.message.sender.id, row.message.sender)"
          :author-avatar="avatarFor?.(row.message.sender.id, row.message.sender) ?? null"
          :resolve-mention="resolveMention"
          @retry="emit('retry', $event)"
          @mention-click="emit('mention-click', $event)"
        />
      </slot>
    </template>
  </div>
</template>
