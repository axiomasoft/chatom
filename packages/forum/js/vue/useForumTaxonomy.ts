/**
 * `useForumTaxonomy` (F2) — reactive categories + tags for filters/pickers. Loads
 * both non-paginated lists (`listCategories` / `listTags`) once on mount and holds
 * them in refs; `reload()` re-fetches both. Errors from either surface on `error`.
 */

import { onMounted, readonly, ref, shallowRef, type Ref } from "vue";
import type { ForumClient } from "../core/client.js";
import type { ForumCategory, ForumTag } from "../core/types.js";
import { useForumClient } from "./useForumClient.js";

/** What {@link useForumTaxonomy} returns. */
export interface UseForumTaxonomy {
  /** The category tree (navigation-ordered). */
  categories: Readonly<Ref<readonly ForumCategory[]>>;
  /** The tag list. */
  tags: Readonly<Ref<readonly ForumTag[]>>;
  /** True while the initial (or a `reload`) fetch is in flight. */
  loading: Readonly<Ref<boolean>>;
  /** The error from the most recent fetch, if any. */
  error: Readonly<Ref<unknown>>;
  /** Re-fetch both categories and tags. */
  reload(): Promise<void>;
}

export function useForumTaxonomy(): UseForumTaxonomy {
  const client = useForumClient();
  return createForumTaxonomy(client);
}

/** The client-injected core, split out so tests can drive it without inject. */
export function createForumTaxonomy(client: ForumClient): UseForumTaxonomy {
  const categories = shallowRef<readonly ForumCategory[]>([]);
  const tags = shallowRef<readonly ForumTag[]>([]);
  const loading = ref(false);
  const error = ref<unknown>(null);

  async function reload(): Promise<void> {
    loading.value = true;
    error.value = null;
    try {
      const [cats, tgs] = await Promise.all([
        client.listCategories(),
        client.listTags(),
      ]);
      categories.value = cats;
      tags.value = tgs;
    } catch (err: unknown) {
      error.value = err;
    } finally {
      loading.value = false;
    }
  }

  onMounted(() => {
    void reload();
  });

  return {
    categories: readonly(categories) as Readonly<Ref<readonly ForumCategory[]>>,
    tags: readonly(tags) as Readonly<Ref<readonly ForumTag[]>>,
    loading: readonly(loading),
    error: readonly(error) as Readonly<Ref<unknown>>,
    reload,
  };
}
