/**
 * `useAcceptAnswer` (F2) — the accept-answer action. Calls
 * `ForumClient.accept(slug, messageId)` and, on success, patches the post list in
 * place through the `markAccepted` seam of {@link useForumTopic} so the accepted
 * post highlights (and any prior accepted post clears) without a full refetch. The
 * server returns the updated {@link ForumTopic}, which the caller may also use.
 */

import { readonly, ref, type Ref } from "vue";
import type { ForumClient } from "../core/client.js";
import type { ForumTopic, TopicSlug } from "../core/types.js";
import { useForumClient } from "./useForumClient.js";

/** The seam that marks a post accepted in the owning post list. */
export type MarkAccepted = (messageId: string) => void;

/** What {@link useAcceptAnswer} returns. */
export interface UseAcceptAnswer {
  /** True while an accept round-trip is in flight. */
  pending: Readonly<Ref<boolean>>;
  /** The error from the most recent accept, if it failed. */
  error: Readonly<Ref<unknown>>;
  /** Accept `messageId` as the topic's answer; patches the list on success. */
  accept(slug: TopicSlug, messageId: string): Promise<ForumTopic>;
}

export function useAcceptAnswer(mark: MarkAccepted): UseAcceptAnswer {
  const client = useForumClient();
  return createAcceptAnswer(client, mark);
}

/** The client-injected core, split out so tests can drive it without inject. */
export function createAcceptAnswer(
  client: ForumClient,
  mark: MarkAccepted,
): UseAcceptAnswer {
  const pending = ref(false);
  const error = ref<unknown>(null);

  async function accept(
    slug: TopicSlug,
    messageId: string,
  ): Promise<ForumTopic> {
    pending.value = true;
    error.value = null;
    try {
      const topic = await client.accept(slug, messageId);
      mark(messageId);
      return topic;
    } catch (err: unknown) {
      error.value = err;
      throw err;
    } finally {
      pending.value = false;
    }
  }

  return {
    pending: readonly(pending),
    error: readonly(error) as Readonly<Ref<unknown>>,
    accept,
  };
}
