/**
 * `useForumTopic(slug)` — a reactive view of one topic: the topic resource
 * plus its flat, cursor-paginated post list, a `reply` action, and the local
 * mutators the vote/accept composables reconcile against.
 *
 * `getTopic` returns the topic fields at the top level with the posts as a nested
 * cursor page (`posts.data` + `posts.meta.next_cursor`). We hold the topic and the
 * accumulated posts in local refs (the forum client is stateless), page older
 * posts through `loadMore()`, and post a REPLY as a CORE message send to the
 * topic's channel — appending the returned {@link ForumPost} optimistically-free
 * (the server echoes the created post, which we push once).
 *
 * `applyVoteProjection` and `markAccepted` are the seams the {@link useForumVote}
 * and {@link useAcceptAnswer} composables call to patch a single post in place, so
 * an optimistic vote / an accepted answer re-renders without a full refetch.
 */

import {
  computed,
  onScopeDispose,
  readonly,
  ref,
  shallowRef,
  toValue,
  watch,
  type MaybeRefOrGetter,
  type Ref,
} from "vue";
import type { ForumClient } from "../headless/client.js";
import type {
  ForumPost,
  ForumReplyInput,
  ForumTopic,
  ForumVoteProjection,
  TopicSlug,
} from "../headless/types.js";
import { useForumClient } from "./useForumClient.js";

/** What {@link useForumTopic} returns. */
export interface UseForumTopic {
  /** The topic resource (null until the first load settles). */
  topic: Readonly<Ref<ForumTopic | null>>;
  /** The accumulated post list (first page + every `loadMore`), oldest-first as served. */
  posts: Readonly<Ref<readonly ForumPost[]>>;
  /** True while a load / `loadMore` / `reply` is in flight. */
  loading: Readonly<Ref<boolean>>;
  /** Whether a next (older) post page is known to exist. */
  hasMore: Readonly<Ref<boolean>>;
  /** The error from the most recent operation, if any. */
  error: Readonly<Ref<unknown>>;
  /** Reload the topic + first post page, discarding accumulated posts + cursor. */
  reload: () => Promise<void>;
  /** Append the next post page via the cursor. Resolves `false` at the end. */
  loadMore: () => Promise<boolean>;
  /**
   * Post a reply to the topic's channel (a core message send with the forum
   * space). Accepts a plain string (→ `{ body }`) or a full {@link ForumReplyInput}.
   * Appends the created post and returns it.
   */
  reply: (input: string | ForumReplyInput) => Promise<ForumPost>;
  /** Patch a post's `extra.vote` + `viewer_state.vote` in place (vote reconcile). */
  applyVoteProjection: (messageId: string, projection: ForumVoteProjection) => void;
  /** Mark a single post accepted (and clear it from every other post). */
  markAccepted: (messageId: string) => void;
}

export function useForumTopic(
  slug: MaybeRefOrGetter<TopicSlug>,
): UseForumTopic {
  const client = useForumClient();
  return createForumTopic(client, slug);
}

/** The client-injected core, split out so tests can drive it without inject. */
export function createForumTopic(
  client: ForumClient,
  slug: MaybeRefOrGetter<TopicSlug>,
): UseForumTopic {
  const currentSlug = computed(() => toValue(slug));

  const topic = shallowRef<ForumTopic | null>(null);
  const posts = shallowRef<readonly ForumPost[]>([]);
  const cursor = ref<string | null>(null);
  const hasMore = ref(false);
  const loading = ref(false);
  const error = ref<unknown>(null);
  /** Bumped at each topic fetch so a slower slug or page cannot overwrite the one on screen. */
  let epoch = 0;

  async function reload(): Promise<void> {
    const generation = ++epoch;
    loading.value = true;
    error.value = null;
    try {
      const view = await client.getTopic(currentSlug.value);
      if (generation !== epoch) {
        return;
      }
      const { posts: page, ...rest } = view;
      topic.value = rest;
      posts.value = page.data;
      cursor.value = page.meta.next_cursor ?? null;
      hasMore.value = page.meta.next_cursor !== null;
    } catch (err: unknown) {
      if (generation !== epoch) {
        return;
      }
      error.value = err;
    } finally {
      if (generation === epoch) {
        loading.value = false;
      }
    }
  }

  async function loadMore(): Promise<boolean> {
    if (cursor.value === null || loading.value) {
      return false;
    }
    const generation = ++epoch;
    const slug = currentSlug.value;
    loading.value = true;
    error.value = null;
    try {
      const view = await client.getTopic(slug, {
        cursor: cursor.value,
      });
      if (generation !== epoch) {
        return false;
      }
      posts.value = [...posts.value, ...view.posts.data];
      cursor.value = view.posts.meta.next_cursor ?? null;
      hasMore.value = view.posts.meta.next_cursor != null;
      return view.posts.data.length > 0;
    } catch (err: unknown) {
      if (generation !== epoch) {
        return false;
      }
      error.value = err;
      return false;
    } finally {
      if (generation === epoch) {
        loading.value = false;
      }
    }
  }

  async function reply(input: string | ForumReplyInput): Promise<ForumPost> {
    const channelId = topic.value?.channel_id;
    if (channelId === undefined) {
      throw new Error(
        "[@axiomasoft/chatom-forum/vue] Cannot reply before the topic has loaded.",
      );
    }
    const generation = epoch;
    const slug = currentSlug.value;
    const payload: ForumReplyInput =
      typeof input === "string" ? { body: input } : input;
    loading.value = true;
    error.value = null;
    try {
      const post = await client.reply(channelId, payload);
      if (generation === epoch && currentSlug.value === slug) {
        posts.value = [...posts.value, post];
      }
      return post;
    } catch (err: unknown) {
      if (generation === epoch) {
        error.value = err;
      }
      throw err;
    } finally {
      if (generation === epoch) {
        loading.value = false;
      }
    }
  }

  function applyVoteProjection(
    messageId: string,
    projection: ForumVoteProjection,
  ): void {
    posts.value = posts.value.map((post) =>
      post.id === messageId ? mergeVote(post, projection) : post,
    );
  }

  function markAccepted(messageId: string): void {
    posts.value = posts.value.map((post) => ({
      ...post,
      extra: {
        vote: post.extra?.vote ?? { score: 0, up_count: 0, down_count: 0 },
        ...(post.extra ?? {}),
        is_accepted: post.id === messageId,
      },
    }));
    if (topic.value !== null) {
      topic.value = { ...topic.value, accepted_message_id: messageId };
    }
  }

  // Switching the slug rebinds + reloads.
  watch(currentSlug, () => {
    void reload();
  });
  void reload();

  onScopeDispose(() => {
    // Nothing to release — the forum client holds no per-topic subscription.
  });

  return {
    topic: readonly(topic) as Readonly<Ref<ForumTopic | null>>,
    posts: readonly(posts) as Readonly<Ref<readonly ForumPost[]>>,
    loading: readonly(loading),
    hasMore: readonly(hasMore),
    error: readonly(error),
    reload,
    loadMore,
    reply,
    applyVoteProjection,
    markAccepted,
  };
}

/** Merge a vote projection onto a post's shared aggregate + viewer ballot. */
function mergeVote(
  post: ForumPost,
  projection: ForumVoteProjection,
): ForumPost {
  const next: ForumPost = {
    ...post,
    extra: {
      ...(post.extra ?? { is_accepted: false }),
      vote: {
        score: projection.score,
        up_count: projection.up_count,
        down_count: projection.down_count,
      },
    },
  };
  if (projection.myVote === 0) {
    // A cleared vote drops the sparse viewer `vote` block entirely. `next` already
    // spread `post`, so an absent viewer_state stays absent — only strip `vote`.
    if (post.viewer_state != null) {
      const restVs = { ...post.viewer_state };
      Reflect.deleteProperty(restVs, "vote");
      next.viewer_state = restVs;
    }
    return next;
  }
  next.viewer_state = {
    ...(post.viewer_state ?? {}),
    vote: { myVote: projection.myVote },
  };
  return next;
}
