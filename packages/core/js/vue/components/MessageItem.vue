<script setup lang="ts">
/**
 * `MessageItem` — one message row.
 *
 * Composes the full message anatomy:
 *   - `Avatar` gutter (url → image, else initials + colour-by-id);
 *   - author label + bubble with mention-highlighted `MessageBody`;
 *   - the file list of the message, rendered by the `chatom.attachments.files` renderer slot when a module registers it;
 *   - `MessageReactions` summary strip (toggle to add/remove your own);
 *   - meta: time, edited marker, pending/failed indicator;
 *   - a hover `MessageActions` menu (react/edit/delete/pin/reply);
 *   - edit-in-place (textarea + save/cancel → `messages.edit`);
 *   - a "Message deleted" placeholder for `type === "deleted"`.
 *
 * Each composed sub-component is resolved from the override registry
 * (`Avatar`, `MessageBody`, `MessageActions`, …), so a consumer can swap any of
 * them globally without forking this row. The named slots
 * (`#avatar`/`#author`/`#body`/`#meta`) still work and win over the registry.
 *
 * `own` aligns the row right; `grouped` collapses the avatar/author for a run of
 * same-author messages. `failed` rows emit `retry` with the local id.
 */
import { computed, nextTick, ref, watch, type Component } from "vue";
import type { ActorRef, StoredMessage } from "@axiomasoft/chatom";
import { useMessageActions } from "../composables/useMessageActions.js";
import type { MentionResolver } from "./mentions.js";
import { FILE_LIST_SLOT, useExtensions } from "../content/nodes.js";
import { resolveComponent, useComponents } from "./registry.js";
import DefaultAvatar from "./Avatar.vue";
import DefaultMessageBody from "./MessageBody.vue";
import DefaultMessageReactions from "./MessageReactions.vue";
import DefaultMessageActions from "./MessageActions.vue";

const props = withDefaults(
  defineProps<{
    /** The message to render (may carry optimistic `_local` state). */
    message: StoredMessage;
    /** True when this message was sent by the acting user (aligns right). */
    own?: boolean;
    /** True when the previous row shares this author (tightens the cluster). */
    grouped?: boolean;
    /** Display name for the author; falls back to the sender id. */
    // eslint-disable-next-line vue/require-default-prop -- Absence selects the wire or renderer fallback.
    authorName?: string;
    /** Avatar image url for the author, if known. */
    // eslint-disable-next-line vue/require-default-prop -- Absence selects the wire or renderer fallback.
    authorAvatar?: string | null;
    /** Optional handle → actor resolver for `@mention` chips in the body. */
    // eslint-disable-next-line vue/require-default-prop -- Absence selects the wire or renderer fallback.
    resolveMention?: MentionResolver | undefined;
    /** Show the reply/quote action in the hover menu. */
    allowReply?: boolean;
  }>(),
  { own: false, grouped: false, allowReply: false },
);

const emit = defineEmits<{
  /** Fired with the local id when a failed message's retry is invoked. */
  (event: "retry", localId: string): void;
  /** Fired with the mentioned actor when a mention chip is clicked. */
  (event: "mention-click", actor: ActorRef): void;
  /** Fired when the user asks to reply to / quote this message. */
  (event: "reply", message: StoredMessage): void;
  /** Fired when an action (delete/pin/react) is rejected by the server. */
  (event: "action-error", error: unknown): void;
}>();

// -- registry-resolved sub-components ----------------------------------------
const registry = useComponents();
const AvatarComponent = computed<Component>(() =>
  resolveComponent(registry, "Avatar", DefaultAvatar),
);
const BodyComponent = computed<Component>(() =>
  resolveComponent(registry, "MessageBody", DefaultMessageBody),
);
const renderers = useExtensions();
const FileListComponent = computed<Component | undefined>(() => renderers[FILE_LIST_SLOT]);
const ReactionsComponent = computed<Component>(() =>
  resolveComponent(registry, "MessageReactions", DefaultMessageReactions),
);
const ActionsComponent = computed<Component>(() =>
  resolveComponent(registry, "MessageActions", DefaultMessageActions),
);

// -- derived display state ----------------------------------------------------
const status = computed(() => props.message._local?.status);
const isAgent = computed(() => (props.message.sender_kind ?? props.message.chatomorigin) === "agent");
const isDeleted = computed(() => props.message.type === "deleted");

const displayName = computed(() => props.authorName ?? props.message.sender.id);

/** `HH:MM` from an ISO timestamp; empty when unparseable/absent. */
const time = computed(() => {
  const iso = props.message.created_at;
  if (!iso) {
    return "";
  }
  const ms = Date.parse(iso);
  if (Number.isNaN(ms)) {
    return "";
  }
  return new Date(ms).toLocaleTimeString([], {
    hour: "2-digit",
    minute: "2-digit",
  });
});

// -- edit-in-place ------------------------------------------------------------
const { edit } = useMessageActions(
  () => props.message.channel_id,
  () => props.message.id,
  () => props.message.sender.id,
  () => props.message.sender.type,
);

const editing = ref(false);
const draft = ref("");
const saving = ref(false);
const editError = ref(false);
const editBox = ref<HTMLTextAreaElement | null>(null);

async function beginEdit(): Promise<void> {
  draft.value = props.message.body ?? "";
  editing.value = true;
  editError.value = false;
  await nextTick();
  editBox.value?.focus();
}

function cancelEdit(): void {
  editing.value = false;
}

async function saveEdit(): Promise<void> {
  const next = draft.value.trim();
  if (next.length === 0 || saving.value) {
    return;
  }
  saving.value = true;
  editError.value = false;
  try {
    await edit(next);
    editing.value = false;
  } catch (error) {
    editError.value = true;
    emit("action-error", error);
  } finally {
    saving.value = false;
  }
}

function onEditKeydown(event: KeyboardEvent): void {
  if (event.key === "Enter" && !event.shiftKey) {
    event.preventDefault();
    void saveEdit();
  } else if (event.key === "Escape") {
    event.preventDefault();
    cancelEdit();
  }
}

// Leaving edit mode if the message switches identity underneath us.
watch(
  () => props.message.id,
  () => {
    editing.value = false;
  },
);
</script>

<template>
  <div
    class="chatom-message"
    :class="{
      'chatom-message--own': own,
      'chatom-message--grouped': grouped,
      'chatom-message--pending': status === 'pending',
      'chatom-message--failed': status === 'failed',
      'chatom-message--deleted': isDeleted,
    }"
    data-testid="message"
    :data-message-id="message.id"
    :data-actor-kind="isAgent ? 'agent' : 'human'"
  >
    <div class="chatom-message__avatar-slot">
      <slot
        v-if="!grouped"
        name="avatar"
        :message="message"
        v-bind="{ name: displayName }"
      >
        <component
          :is="AvatarComponent"
          :id="message.sender.id"
          :name="displayName"
          :src="authorAvatar ?? null"
          size="sm"
        />
      </slot>
    </div>

    <div class="chatom-message__content">
      <slot
        v-if="!grouped && !own"
        name="author"
        :message="message"
        v-bind="{ name: displayName }"
      >
        <span class="chatom-message__author">{{ displayName }}</span>
      </slot>

      <div class="chatom-message__bubble">
        <!-- Edit-in-place mode replaces the body with a textarea. -->
        <form
          v-if="editing"
          class="chatom-message__edit"
          @submit.prevent="saveEdit"
        >
          <textarea
            ref="editBox"
            v-model="draft"
            class="chatom-message__edit-box"
            rows="1"
            @keydown="onEditKeydown"
          />
          <div class="chatom-message__edit-actions">
            <button
              type="submit"
              class="chatom-message__edit-save"
              :disabled="saving || draft.trim().length === 0"
            >
              Save
            </button>
            <button
              type="button"
              class="chatom-message__edit-cancel"
              @click="cancelEdit"
            >
              Cancel
            </button>
          </div>
          <span
            v-if="editError"
            class="chatom-message__edit-error"
          >
            Edit failed.
          </span>
        </form>

        <template v-else>
          <slot
            name="body"
            :message="message"
          >
            <component
              :is="BodyComponent"
              :message="message"
              :resolve-mention="resolveMention"
              @mention-click="emit('mention-click', $event)"
            />
          </slot>

          <component
            :is="FileListComponent"
            v-if="FileListComponent && message.attachments?.length"
            :files="message.attachments"
          />
        </template>

        <!-- Hover action menu — not shown on deleted rows or while editing. -->
        <div
          v-if="!isDeleted && !editing"
          class="chatom-message__actions"
        >
          <component
            :is="ActionsComponent"
            :message="message"
            :allow-reply="allowReply"
            @edit="beginEdit"
            @reply="emit('reply', message)"
            @error="emit('action-error', $event)"
          />
        </div>
      </div>

      <slot
        name="meta"
        :message="message"
        :time="time"
      >
        <div class="chatom-message__meta">
          <span
            v-if="isAgent"
            class="chatom-message__agent"
            aria-label="Agent"
          >Agent</span>
          <time
            v-if="time"
            class="chatom-message__time"
            :datetime="message.created_at ?? undefined"
          >
            {{ time }}
          </time>
          <span
            v-if="message.edited_at && !isDeleted"
            class="chatom-message__edited"
          >
            edited
          </span>
          <span
            v-if="status === 'pending'"
            class="chatom-message__indicator"
            aria-label="Sending"
          >…</span>
          <button
            v-else-if="status === 'failed'"
            type="button"
            class="chatom-message__retry"
            @click="emit('retry', message.id)"
          >
            Retry
          </button>
        </div>
      </slot>

      <component
        :is="ReactionsComponent"
        v-if="!isDeleted"
        :message="message"
      />
    </div>
  </div>
</template>
