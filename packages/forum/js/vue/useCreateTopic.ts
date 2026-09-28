/**
 * `useCreateTopic` (F2) — the create-topic action. Thin wrapper over
 * `ForumClient.createTopic`: tracks a `creating` flag + the last error and returns
 * the created {@link ForumTopic} so the caller can navigate to its slug.
 */

import { readonly, ref, type Ref } from "vue";
import type { ForumClient } from "../core/client.js";
import type { CreateTopicInput, ForumTopic } from "../core/types.js";
import { useForumClient } from "./useForumClient.js";

/** What {@link useCreateTopic} returns. */
export interface UseCreateTopic {
  /** True while a create round-trip is in flight. */
  creating: Readonly<Ref<boolean>>;
  /** The error from the most recent create, if it failed. */
  error: Readonly<Ref<unknown>>;
  /** Open a topic; resolves the created {@link ForumTopic} (rejects on failure). */
  create(input: CreateTopicInput): Promise<ForumTopic>;
}

export function useCreateTopic(): UseCreateTopic {
  const client = useForumClient();
  return createCreateTopic(client);
}

/** The client-injected core, split out so tests can drive it without inject. */
export function createCreateTopic(client: ForumClient): UseCreateTopic {
  const creating = ref(false);
  const error = ref<unknown>(null);

  async function create(input: CreateTopicInput): Promise<ForumTopic> {
    creating.value = true;
    error.value = null;
    try {
      return await client.createTopic(input);
    } catch (err: unknown) {
      error.value = err;
      throw err;
    } finally {
      creating.value = false;
    }
  }

  return {
    creating: readonly(creating),
    error: readonly(error) as Readonly<Ref<unknown>>,
    create,
  };
}
