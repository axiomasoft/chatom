<script setup lang="ts">
/**
 * `ForumTopicView` (F2) — a single topic: the OP + the flat post list, each post
 * rendered by {@link ForumPostCard} (rich body via `@axiomasoft/chatom/vue`'s `ChatomContent`,
 * per-post optimistic vote, the accepted-answer highlight + Accept action), a
 * cursor "load more", and a reply composer that sends a plain/rich body via
 * `useForumTopic().reply`.
 *
 * State + actions come from the forum composables: {@link useForumTopic} owns the
 * topic + posts and exposes the reconcile seams; {@link useForumVote} drives the
 * OPTIMISTIC vote (patching `myVote` + score locally, reconciling on the response)
 * through that seam; {@link useAcceptAnswer} patches the accepted post in place.
 *
 * The OP is the post whose id is the topic's `first_message_id` (accept never
 * offered on it). `canAccept` gates the Accept action for the whole view.
 *
 * Tokens only (`--chatom-*`), light/dark aware. No `v-html`.
 */
import { computed, ref, toRef } from "vue";
import type { ForumPost, ForumVoteValue, TopicSlug } from "../core/types.js";
import { useForumTopic } from "./useForumTopic.js";
import { useForumVote } from "./useForumVote.js";
import { useAcceptAnswer } from "./useAcceptAnswer.js";
import ForumPostCard from "./ForumPostCard.vue";

const props = withDefaults(
  defineProps<{
    /** The topic slug to view. */
    slug: TopicSlug;
    /** Whether the viewer may accept an answer (shows the Accept action). */
    canAccept?: boolean;
  }>(),
  { canAccept: false },
);

const {
  topic,
  posts,
  loading,
  hasMore,
  error,
  loadMore,
  reply,
  applyVoteProjection,
  markAccepted,
} = useForumTopic(toRef(props, "slug"));

const { vote, pending: votePending } = useForumVote(applyVoteProjection);
const { accept } = useAcceptAnswer(markAccepted);

const draft = ref("");
const replying = ref(false);

/** The OP is the topic's first post; the Accept action is never offered on it. */
function isOriginalPost(post: ForumPost): boolean {
  return topic.value?.first_message_id === post.id;
}

function canAcceptPost(post: ForumPost): boolean {
  return props.canAccept && !isOriginalPost(post);
}

function onVote(post: ForumPost, value: ForumVoteValue): void {
  const desired = post.viewer_state?.vote?.myVote === value ? 0 : value;
  void vote(post, desired);
}

function onAccept(post: ForumPost): void {
  void accept(props.slug, post.id);
}

async function submitReply(): Promise<void> {
  const body = draft.value.trim();
  if (body.length === 0 || replying.value) {
    return;
  }
  replying.value = true;
  try {
    await reply(body);
    draft.value = "";
  } finally {
    replying.value = false;
  }
}

const hasPosts = computed(() => posts.value.length > 0);
</script>

<template>
  <section
    class="chatom-forum-topic"
    data-testid="forum-topic-view"
  >
    <header
      v-if="topic"
      class="chatom-forum-topic__header"
    >
      <h1
        class="chatom-forum-topic__title"
        data-testid="forum-topic-title"
      >
        {{
          (typeof (!Array.isArray(topic.seo_meta)
            ? topic.seo_meta?.title
            : undefined) === "string" &&
            (!Array.isArray(topic.seo_meta)
              ? topic.seo_meta?.title
              : undefined)) ||
            topic.slug
        }}
      </h1>
      <span
        v-if="topic.accepted_message_id"
        class="chatom-forum-topic__solved"
        data-testid="forum-topic-solved"
      >
        Solved
      </span>
    </header>

    <p
      v-if="error"
      class="chatom-forum-topic__error"
      role="alert"
      data-testid="forum-topic-error"
    >
      Failed to load the topic.
    </p>

    <div class="chatom-forum-topic__posts">
      <ForumPostCard
        v-for="post in posts"
        :key="post.id"
        :post="post"
        :can-accept="canAcceptPost(post)"
        :vote-pending="votePending"
        @vote="onVote"
        @accept="onAccept"
      />
    </div>

    <p
      v-if="!hasPosts && !loading"
      class="chatom-forum-topic__empty"
      data-testid="forum-topic-empty"
    >
      No posts yet.
    </p>

    <button
      v-if="hasMore"
      type="button"
      class="chatom-forum-topic__more"
      :disabled="loading"
      data-testid="forum-topic-load-more"
      @click="loadMore()"
    >
      {{ loading ? "Loading…" : "Load more" }}
    </button>

    <form
      class="chatom-forum-topic__composer"
      @submit.prevent="submitReply"
    >
      <textarea
        v-model="draft"
        class="chatom-forum-topic__reply-input"
        rows="3"
        placeholder="Write a reply…"
        data-testid="forum-reply-input"
      />
      <button
        type="submit"
        class="chatom-forum-topic__reply-submit"
        :disabled="replying || draft.trim().length === 0"
        data-testid="forum-reply-submit"
      >
        {{ replying ? "Sending…" : "Reply" }}
      </button>
    </form>
  </section>
</template>

<style>
.chatom-forum-topic {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-3, 0.75rem);
  color: var(--chatom-color-text, #111);
  font-family: var(--chatom-font-sans, system-ui, sans-serif);
}

.chatom-forum-topic__header {
  display: flex;
  align-items: center;
  gap: var(--chatom-spacing-2, 0.5rem);
}

.chatom-forum-topic__title {
  margin: 0;
  font-size: var(--chatom-font-size-lg, 1.0625rem);
  font-weight: var(--chatom-font-weight-semibold, 600);
}

.chatom-forum-topic__solved {
  padding: 0 var(--chatom-spacing-2, 0.5rem);
  border-radius: var(--chatom-radius-full, 9999px);
  background: var(--chatom-color-online, #16a34a);
  color: var(--chatom-color-text-on-primary, #fff);
  font-size: var(--chatom-font-size-xs, 0.75rem);
  line-height: 1.6;
}

.chatom-forum-topic__posts {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-2, 0.5rem);
}

.chatom-forum-topic__error {
  margin: 0;
  color: var(--chatom-color-danger, #dc2626);
}

.chatom-forum-topic__empty {
  margin: 0;
  color: var(--chatom-color-text-muted, #666);
}

.chatom-forum-topic__more {
  align-self: center;
  padding: var(--chatom-spacing-2, 0.5rem) var(--chatom-spacing-4, 1rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 6px);
  background: var(--chatom-color-surface, #fff);
  color: inherit;
  font: inherit;
  cursor: pointer;
}

.chatom-forum-topic__more:disabled {
  opacity: 0.6;
  cursor: progress;
}

.chatom-forum-topic__composer {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-2, 0.5rem);
}

.chatom-forum-topic__reply-input {
  inline-size: 100%;
  padding: var(--chatom-spacing-2, 0.5rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 6px);
  background: var(--chatom-color-surface, #fff);
  color: var(--chatom-color-text, #111);
  font: inherit;
  resize: vertical;
}

.chatom-forum-topic__reply-submit {
  align-self: flex-end;
  padding: var(--chatom-spacing-2, 0.5rem) var(--chatom-spacing-4, 1rem);
  border: none;
  border-radius: var(--chatom-radius-sm, 6px);
  background: var(--chatom-color-primary, #2563eb);
  color: var(--chatom-color-text-on-primary, #fff);
  font: inherit;
  cursor: pointer;
}

.chatom-forum-topic__reply-submit:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}
</style>
