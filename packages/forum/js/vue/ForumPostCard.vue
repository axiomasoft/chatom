<script setup lang="ts">
/**
 * `ForumPostCard` (F2) — one forum post: an avatar + author, the rich body walked
 * by `@axiomasoft/chatom/vue`'s `ChatomContent` (so mentions/links/polls render), a per-post
 * vote control (up/down arrows + score reflecting `myVote`, optimistic via the
 * emitted `vote` event), the ACCEPTED-answer highlight and an optional "Accept"
 * action.
 *
 * The card is presentational: it emits `vote` / `accept` and the parent
 * (`ForumTopicView`) drives the optimistic composables — so the card re-renders
 * purely from the post it is given. `channelId`/`messageId` are threaded into
 * `ChatomContent` so a stateful extension (e.g. a poll) resolves its action target.
 *
 * Tokens only (`--chatom-*`), light/dark aware. No `v-html`.
 */
import { computed } from "vue";
import type { ForumPost, ForumVoteValue } from "../core/types.js";
import { Avatar, ChatomContent } from "@axiomasoft/chatom/vue";

const props = defineProps<{
  /** The post to render. */
  post: ForumPost;
  /** Whether the viewer may accept this post as the answer. */
  canAccept?: boolean;
  /** Disable the vote controls (a vote is already in flight). */
  votePending?: boolean;
}>();

const emit = defineEmits<{
  /** Cast/clear a vote: the parent applies it optimistically. */
  (event: "vote", post: ForumPost, value: ForumVoteValue): void;
  /** Accept this post as the topic's answer. */
  (event: "accept", post: ForumPost): void;
}>();

const score = computed(() => props.post.extra?.vote.score ?? 0);
const myVote = computed<ForumVoteValue>(
  () => props.post.viewer_state?.vote?.myVote ?? 0,
);
const isAccepted = computed(() => props.post.extra?.is_accepted === true);

/** Whether the post carries a structured document to walk (else plain body). */
const hasDocument = computed(
  () => props.post.content != null && Array.isArray(props.post.content.content),
);
</script>

<template>
  <article
    class="chatom-forum-post"
    :class="{ 'chatom-forum-post--accepted': isAccepted }"
    :data-testid="`forum-post-${post.id}`"
  >
    <div class="chatom-forum-post__vote">
      <button
        type="button"
        class="chatom-forum-post__arrow"
        :class="{ 'chatom-forum-post__arrow--active': myVote === 1 }"
        :aria-pressed="myVote === 1"
        aria-label="Upvote"
        :disabled="votePending"
        :data-testid="`forum-vote-up-${post.id}`"
        @click="emit('vote', post, 1)"
      >
        ▲
      </button>
      <span
        class="chatom-forum-post__score"
        :data-testid="`forum-score-${post.id}`"
      >
        {{ score }}
      </span>
      <button
        type="button"
        class="chatom-forum-post__arrow"
        :class="{ 'chatom-forum-post__arrow--active': myVote === -1 }"
        :aria-pressed="myVote === -1"
        aria-label="Downvote"
        :disabled="votePending"
        :data-testid="`forum-vote-down-${post.id}`"
        @click="emit('vote', post, -1)"
      >
        ▼
      </button>
    </div>

    <div class="chatom-forum-post__main">
      <header class="chatom-forum-post__header">
        <Avatar
          :id="post.sender.id"
          size="sm"
        />
        <span class="chatom-forum-post__author">{{ post.sender.id }}</span>
        <span
          v-if="isAccepted"
          class="chatom-forum-post__accepted-badge"
          data-testid="forum-accepted-badge"
        >
          ✓ Accepted
        </span>
      </header>

      <ChatomContent
        v-if="hasDocument"
        class="chatom-forum-post__body"
        :doc="post.content"
        :nodes="post.nodes"
        :attachments="post.attachments"
        :channel-id="post.channel_id"
        :message-id="post.id"
      />
      <p
        v-else
        class="chatom-forum-post__body"
      >
        {{ post.body }}
      </p>

      <footer
        v-if="canAccept"
        class="chatom-forum-post__actions"
      >
        <button
          type="button"
          class="chatom-forum-post__accept"
          :data-testid="`forum-accept-${post.id}`"
          @click="emit('accept', post)"
        >
          Accept answer
        </button>
      </footer>
    </div>
  </article>
</template>

<style>
.chatom-forum-post {
  display: flex;
  gap: var(--chatom-spacing-3, 0.75rem);
  padding: var(--chatom-spacing-3, 0.75rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-md, 10px);
  background: var(--chatom-color-surface, #fff);
  color: var(--chatom-color-text, #111);
}

.chatom-forum-post--accepted {
  border-color: var(--chatom-color-online, #16a34a);
  box-shadow: inset 3px 0 0 var(--chatom-color-online, #16a34a);
}

.chatom-forum-post__vote {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--chatom-spacing-1, 0.25rem);
}

.chatom-forum-post__arrow {
  border: none;
  background: transparent;
  color: var(--chatom-color-text-muted, #666);
  font-size: var(--chatom-font-size-md, 0.9375rem);
  line-height: 1;
  cursor: pointer;
  padding: var(--chatom-spacing-1, 0.25rem);
}

.chatom-forum-post__arrow:hover:not(:disabled) {
  color: var(--chatom-color-text, #111);
}

.chatom-forum-post__arrow--active {
  color: var(--chatom-color-primary, #2563eb);
}

.chatom-forum-post__arrow:disabled {
  opacity: 0.6;
  cursor: progress;
}

.chatom-forum-post__score {
  font-variant-numeric: tabular-nums;
  font-weight: var(--chatom-font-weight-semibold, 600);
}

.chatom-forum-post__main {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-2, 0.5rem);
  flex: 1;
  min-inline-size: 0;
}

.chatom-forum-post__header {
  display: flex;
  align-items: center;
  gap: var(--chatom-spacing-2, 0.5rem);
}

.chatom-forum-post__author {
  font-weight: var(--chatom-font-weight-medium, 500);
  font-size: var(--chatom-font-size-sm, 0.8125rem);
}

.chatom-forum-post__accepted-badge {
  margin-inline-start: auto;
  padding: 0 var(--chatom-spacing-2, 0.5rem);
  border-radius: var(--chatom-radius-full, 9999px);
  background: var(--chatom-color-online, #16a34a);
  color: var(--chatom-color-text-on-primary, #fff);
  font-size: var(--chatom-font-size-xs, 0.75rem);
  line-height: 1.6;
}

.chatom-forum-post__body {
  margin: 0;
  line-height: 1.5;
  overflow-wrap: anywhere;
}

.chatom-forum-post__actions {
  display: flex;
}

.chatom-forum-post__accept {
  padding: var(--chatom-spacing-1, 0.25rem) var(--chatom-spacing-3, 0.75rem);
  border: 1px solid var(--chatom-color-online, #16a34a);
  border-radius: var(--chatom-radius-sm, 6px);
  background: transparent;
  color: var(--chatom-color-online, #16a34a);
  font: inherit;
  cursor: pointer;
}

.chatom-forum-post__accept:hover {
  background: var(--chatom-color-online, #16a34a);
  color: var(--chatom-color-text-on-primary, #fff);
}
</style>
