/**
 * `useForumVote` — the OPTIMISTIC vote action for forum posts.
 *
 * On `vote(post, value)` it patches the post's `myVote` + shared `score`/counts
 * LOCALLY (through the `applyVoteProjection` seam of {@link useForumTopic}) so the
 * arrows + score move instantly, then POSTs and RECONCILES from the authoritative
 * {@link ForumVoteProjection} the server returns. On failure it rolls back to the
 * pre-vote projection. The value names the desired ballot; `0` explicitly clears it.
 *
 * The composable is patch-oriented (it never re-fetches): pass the seam that owns
 * the post list — `useForumTopic().applyVoteProjection` — so one vote re-renders
 * exactly one row.
 */

import { readonly, ref, type Ref } from "vue";
import type { ForumClient } from "../headless/client.js";
import type {
  ForumPost,
  ForumVoteProjection,
  ForumVoteValue,
} from "../headless/types.js";
import { useForumClient } from "./useForumClient.js";

/** The seam that applies a reconciled projection to the owning post list. */
export type ApplyVoteProjection = (
  messageId: string,
  projection: ForumVoteProjection,
) => void;

/** What {@link useForumVote} returns. */
export interface UseForumVote {
  /** True while a vote round-trip is in flight. */
  pending: Readonly<Ref<boolean>>;
  /** The error from the most recent vote, if it failed (after rollback). */
  error: Readonly<Ref<unknown>>;
  /**
   * Cast (`1`/`-1`) or clear (`0`) the actor's vote on a post. Optimistically patches
   * the post, then reconciles
   * from the server projection; rolls back on error. Resolves the reconciled
   * projection (or the rolled-back one on failure).
   */
  vote: (post: ForumPost, value: ForumVoteValue) => Promise<ForumVoteProjection>;
}

export function useForumVote(apply: ApplyVoteProjection): UseForumVote {
  const client = useForumClient();
  return createForumVote(client, apply);
}

/** The client-injected core, split out so tests can drive it without inject. */
export function createForumVote(
  client: ForumClient,
  apply: ApplyVoteProjection,
): UseForumVote {
  const pending = ref(false);
  const error = ref<unknown>(null);
  const latestPostVotes = new Map<string, number>();
  let sequence = 0;
  let inFlight = 0;

  async function vote(
    post: ForumPost,
    value: ForumVoteValue,
  ): Promise<ForumVoteProjection> {
    const token = ++sequence;
    latestPostVotes.set(post.id, token);
    const before = snapshot(post);
    const optimistic = project(before, value);
    apply(post.id, optimistic);

    inFlight += 1;
    pending.value = true;
    error.value = null;
    try {
      const reconciled = await client.vote(post.id, value);
      if (latestPostVotes.get(post.id) === token) {
        apply(post.id, reconciled);
      }
      return reconciled;
    } catch (err: unknown) {
      if (latestPostVotes.get(post.id) === token) {
        // Roll the row back to its pre-vote state.
        apply(post.id, before);
        error.value = err;
      }
      return before;
    } finally {
      if (latestPostVotes.get(post.id) === token) {
        latestPostVotes.delete(post.id);
      }
      inFlight -= 1;
      pending.value = inFlight > 0;
    }
  }

  return {
    pending: readonly(pending),
    error: readonly(error),
    vote,
  };
}

/** The current projection of a post (ballot + shared aggregate). */
function snapshot(post: ForumPost): ForumVoteProjection {
  const agg = post.extra?.vote ?? { score: 0, up_count: 0, down_count: 0 };
  const myVote = post.viewer_state?.vote?.myVote ?? 0;
  return {
    myVote,
    score: agg.score,
    up_count: agg.up_count,
    down_count: agg.down_count,
  };
}

/**
 * Compute the projection after moving from `before.myVote` to `target`, adjusting
 * the shared aggregate by the delta of the actor's own ballot (clamped at zero).
 */
function project(
  before: ForumVoteProjection,
  target: ForumVoteValue,
): ForumVoteProjection {
  const wasUp = before.myVote === 1 ? 1 : 0;
  const wasDown = before.myVote === -1 ? 1 : 0;
  const isUp = target === 1 ? 1 : 0;
  const isDown = target === -1 ? 1 : 0;

  const up_count = Math.max(0, before.up_count + (isUp - wasUp));
  const down_count = Math.max(0, before.down_count + (isDown - wasDown));
  return {
    myVote: target,
    up_count,
    down_count,
    score: up_count - down_count,
  };
}
