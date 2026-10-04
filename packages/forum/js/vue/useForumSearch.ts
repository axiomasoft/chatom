/**
 * `useForumSearch` (F2) — a reactive, cursor-paginated search. `search(options)`
 * runs a fresh query (resetting results + cursor); `loadMore()` appends the next
 * page when the sort is cursor-paged (`recent`). A `relevance` search returns a
 * bounded top-N with no cursor, so `hasMore` is simply false there.
 */

import { readonly, ref, shallowRef, type Ref } from "vue";
import type { ForumClient, SearchOptions } from "../core/client.js";
import type { ForumSearchResult } from "../core/types.js";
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
  search(options?: SearchOptions): Promise<void>;
  /** Append the next page via the cursor. Resolves `false` at the end. */
  loadMore(): Promise<boolean>;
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

  async function search(options: SearchOptions = {}): Promise<void> {
    lastOptions = options;
    loading.value = true;
    error.value = null;
    try {
      const page = await client.search(options);
      results.value = page.data;
      cursor.value = page.meta.next_cursor ?? null;
      hasMore.value = page.meta.next_cursor !== null;
    } catch (err: unknown) {
      error.value = err;
    } finally {
      loading.value = false;
    }
  }

  async function loadMore(): Promise<boolean> {
    if (cursor.value === null || loading.value) {
      return false;
    }
    loading.value = true;
    error.value = null;
    try {
      const page = await client.search({
        ...lastOptions,
        cursor: cursor.value,
      });
      results.value = [...results.value, ...page.data];
      cursor.value = page.meta.next_cursor ?? null;
      hasMore.value = page.meta.next_cursor !== null;
      return page.data.length > 0;
    } catch (err: unknown) {
      error.value = err;
      return false;
    } finally {
      loading.value = false;
    }
  }

  return {
    results: readonly(results) as Readonly<Ref<readonly ForumSearchResult[]>>,
    loading: readonly(loading),
    hasMore: readonly(hasMore),
    error: readonly(error) as Readonly<Ref<unknown>>,
    search,
    loadMore,
  };
}
