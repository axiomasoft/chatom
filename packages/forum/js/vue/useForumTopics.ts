/**
 * `useForumTopics` — a reactive, cursor-paginated view of the topic feed.
 *
 * Wraps `ForumClient.listTopics`: the `{ sort, category, tag }` options may be
 * reactive (refs/getters), so switching a sort tab or a filter rebinds and
 * re-loads the first page. `loadMore()` stitches the next page via the stored
 * cursor (`meta.next_cursor`); `hasMore` reflects it. State lives in local refs
 * driven by the client — the forum client is stateless (no store), so this
 * composable owns the list the way `useMessages` owns a channel's history.
 */

import {
  computed,
  onMounted,
  readonly,
  ref,
  shallowRef,
  toValue,
  watch,
  type MaybeRefOrGetter,
  type Ref,
} from "vue";
import type { ForumClient } from "../headless/client.js";
import type { ForumFeedSort, ForumTopic } from "../headless/types.js";
import { useForumClient } from "./useForumClient.js";

/** Reactive options for {@link useForumTopics}. Each field may be a ref/getter. */
export interface UseForumTopicsOptions {
  /** The feed order (hot/top/latest/new). Changing it re-loads the first page. */
  sort?: MaybeRefOrGetter<ForumFeedSort | undefined>;
  /** Filter by category SLUG. Changing it re-loads the first page. */
  category?: MaybeRefOrGetter<string | undefined>;
  /** Filter by tag SLUG. Changing it re-loads the first page. */
  tag?: MaybeRefOrGetter<string | undefined>;
  /** Page size passed through to the client. */
  limit?: number;
  /** Skip the automatic first-page load on mount (drive it via `reload`). */
  immediate?: boolean;
}

/** What {@link useForumTopics} returns. */
export interface UseForumTopics {
  /** The accumulated, reactive topic list (first page + every `loadMore`). */
  topics: Readonly<Ref<readonly ForumTopic[]>>;
  /** True while a first-page load or a `loadMore` is in flight. */
  loading: Readonly<Ref<boolean>>;
  /** Whether a next page is known to exist (a non-null cursor). */
  hasMore: Readonly<Ref<boolean>>;
  /** The error from the most recent load, if any. */
  error: Readonly<Ref<unknown>>;
  /** Reload from the first page, discarding the accumulated list + cursor. */
  reload: () => Promise<void>;
  /** Append the next page via the cursor. Resolves `false` at the end. */
  loadMore: () => Promise<boolean>;
}

export function useForumTopics(
  options: UseForumTopicsOptions = {},
): UseForumTopics {
  const client = useForumClient();
  return createForumTopics(client, options);
}

/** The client-injected core, split out so tests can drive it without inject. */
export function createForumTopics(
  client: ForumClient,
  options: UseForumTopicsOptions = {},
): UseForumTopics {
  const topics = shallowRef<readonly ForumTopic[]>([]);
  const cursor = ref<string | null>(null);
  const hasMore = ref(false);
  const loading = ref(false);
  const error = ref<unknown>(null);
  /** Bumped at each reload or page fetch so a slower response cannot overwrite a newer one. */
  let epoch = 0;

  const filters = computed(() => ({
    sort: toValue(options.sort),
    category: toValue(options.category),
    tag: toValue(options.tag),
  }));

  function query(cur: string | undefined) {
    const f = filters.value;
    return {
      ...(f.sort !== undefined ? { sort: f.sort } : {}),
      ...(f.category !== undefined ? { category: f.category } : {}),
      ...(f.tag !== undefined ? { tag: f.tag } : {}),
      ...(options.limit !== undefined ? { limit: options.limit } : {}),
      ...(cur !== undefined ? { cursor: cur } : {}),
    };
  }

  async function reload(): Promise<void> {
    const generation = ++epoch;
    loading.value = true;
    error.value = null;
    try {
      const page = await client.listTopics(query(undefined));
      if (generation !== epoch) {
        return;
      }
      topics.value = page.data;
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
    loading.value = true;
    error.value = null;
    try {
      const page = await client.listTopics(query(cursor.value));
      if (generation !== epoch) {
        return false;
      }
      topics.value = [...topics.value, ...page.data];
      cursor.value = page.meta.next_cursor ?? null;
      hasMore.value = page.meta.next_cursor !== null;
      return page.data.length > 0;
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

  // A filter change resets the feed and re-loads from the first page.
  watch(filters, () => {
    void reload();
  });

  if (options.immediate !== false) {
    onMounted(() => {
      void reload();
    });
  }

  return {
    topics: readonly(topics) as Readonly<Ref<readonly ForumTopic[]>>,
    loading: readonly(loading),
    hasMore: readonly(hasMore),
    error: readonly(error),
    reload,
    loadMore,
  };
}
