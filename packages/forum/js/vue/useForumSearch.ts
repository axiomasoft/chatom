/**
 * `useForumSearch` — a reactive, cursor-paginated search. `search(options)`
 * runs a fresh query (resetting results + cursor); `loadMore()` appends the next
 * page when the sort is cursor-paged (`recent`). A `relevance` search returns a
 * bounded top-N with no cursor, so `hasMore` is simply false there.
 */

import { readonly, ref, shallowReadonly, shallowRef, type Ref } from "vue";
import type { ForumClient, SearchOptions } from "../headless/client.js";
import type { ForumSearchResult } from "../headless/types.js";
import { useForumClient } from "./useForumClient.js";

/** What {@link useForumSearch} returns. */
export interface UseForumSearch {
  /** The accumulated result list (query + every `loadMore`). */
  results: Readonly<Ref<readonly ForumSearchResult[]>>;
  /** True while a query / `loadMore` is in flight. */
  loading: Readonly<Ref<boolean>>;
  /** Whether a next page is known to exist (cursor-paged sorts only). */
  hasMore: Readonly<Ref<boolean>>;
  /** The error from the most recent query, if any. */
  error: Readonly<Ref<unknown>>;
  /** Run a fresh search, replacing the results + cursor. */
  search: (options?: SearchOptions) => Promise<void>;
  /** Append the next page via the cursor. Resolves `false` at the end. */
  loadMore: () => Promise<boolean>;
}

export function useForumSearch(): UseForumSearch {
  const client = useForumClient();
  return createForumSearch(client);
}

/** The client-injected core, split out so tests can drive it without inject. */
export function createForumSearch(client: ForumClient): UseForumSearch {
  const results = shallowRef<readonly ForumSearchResult[]>([]);
  const cursor = ref<string | null>(null);
  const hasMore = ref(false);
  const loading = ref(false);
  const error = ref<unknown>(null);
  let lastOptions: SearchOptions = {};
  let epoch = 0;

  async function search(options: SearchOptions = {}): Promise<void> {
    const generation = ++epoch;
    lastOptions = options;
    loading.value = true;
    error.value = null;
    try {
      const page = await client.search(options);
      if (generation !== epoch) return;
      results.value = page.data;
      cursor.value = page.meta.next_cursor ?? null;
      hasMore.value = page.meta.next_cursor !== null;
    } catch (err: unknown) {
      if (generation === epoch) error.value = err;
    } finally {
      if (generation === epoch) loading.value = false;
    }
  }

  async function loadMore(): Promise<boolean> {
    if (cursor.value === null || loading.value) {
      return false;
    }
    const generation = epoch;
    loading.value = true;
    error.value = null;
    try {
      const page = await client.search({
        ...lastOptions,
        cursor: cursor.value,
      });
      if (generation !== epoch) return false;
      results.value = [...results.value, ...page.data];
      cursor.value = page.meta.next_cursor ?? null;
      hasMore.value = page.meta.next_cursor !== null;
      return page.data.length > 0;
    } catch (err: unknown) {
      if (generation === epoch) error.value = err;
      return false;
    } finally {
      if (generation === epoch) loading.value = false;
    }
  }

  return {
    results: shallowReadonly(results),
    loading: readonly(loading),
    hasMore: readonly(hasMore),
    error: readonly(error),
    search,
    loadMore,
  };
}
