<script setup lang="ts">
/**
 * `ForumSearch` (F2) — a minimal search box + results list over
 * {@link useForumSearch}. Type a query, submit, and the matching post snippets
 * render (each linking to its topic channel/message via an emitted event). A
 * cursor "load more" appends the next page for the cursor-paged `recent` sort.
 *
 * Tokens only (`--chatom-*`), light/dark aware. No `v-html` — snippets render as
 * plain text.
 */
import { ref } from "vue";
import type { ForumSearchResult } from "../core/types.js";
import { useForumSearch } from "./useForumSearch.js";

const emit = defineEmits</** Fired when a result is activated, with the hit. */
(event: "open-result", result: ForumSearchResult) => void>();

const term = ref("");
const { results, loading, hasMore, error, search, loadMore } = useForumSearch();

function submit(): void {
  const q = term.value.trim();
  void search(q.length > 0 ? { q } : {});
}
</script>

<template>
  <section
    class="chatom-forum-search"
    data-testid="forum-search"
  >
    <form
      class="chatom-forum-search__form"
      @submit.prevent="submit"
    >
      <input
        v-model="term"
        type="search"
        class="chatom-forum-search__input"
        placeholder="Search the forum…"
        data-testid="forum-search-input"
      >
      <button
        type="submit"
        class="chatom-forum-search__submit"
        :disabled="loading"
        data-testid="forum-search-submit"
      >
        {{ loading ? "…" : "Search" }}
      </button>
    </form>

    <p
      v-if="error"
      class="chatom-forum-search__error"
      role="alert"
      data-testid="forum-search-error"
    >
      Search failed.
    </p>

    <ul
      class="chatom-forum-search__results"
      role="list"
    >
      <li
        v-for="result in results"
        :key="result.message_id"
        class="chatom-forum-search__result"
      >
        <button
          type="button"
          class="chatom-forum-search__result-button"
          :data-testid="`forum-search-result-${result.message_id}`"
          @click="emit('open-result', result)"
        >
          <span
            v-if="result.is_accepted"
            class="chatom-forum-search__accepted"
          >✓</span>
          <span class="chatom-forum-search__snippet">{{ result.snippet }}</span>
        </button>
      </li>
    </ul>

    <button
      v-if="hasMore"
      type="button"
      class="chatom-forum-search__more"
      :disabled="loading"
      data-testid="forum-search-load-more"
      @click="loadMore()"
    >
      {{ loading ? "Loading…" : "Load more" }}
    </button>
  </section>
</template>

<style>
.chatom-forum-search {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-2, 0.5rem);
  color: var(--chatom-color-text, #111);
  font-family: var(--chatom-font-sans, system-ui, sans-serif);
}

.chatom-forum-search__form {
  display: flex;
  gap: var(--chatom-spacing-2, 0.5rem);
}

.chatom-forum-search__input {
  flex: 1;
  padding: var(--chatom-spacing-2, 0.5rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 6px);
  background: var(--chatom-color-surface, #fff);
  color: var(--chatom-color-text, #111);
  font: inherit;
}

.chatom-forum-search__submit,
.chatom-forum-search__more {
  padding: var(--chatom-spacing-2, 0.5rem) var(--chatom-spacing-3, 0.75rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 6px);
  background: var(--chatom-color-surface, #fff);
  color: inherit;
  font: inherit;
  cursor: pointer;
}

.chatom-forum-search__submit:disabled,
.chatom-forum-search__more:disabled {
  opacity: 0.6;
  cursor: progress;
}

.chatom-forum-search__results {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-1, 0.25rem);
}

.chatom-forum-search__result-button {
  display: flex;
  align-items: center;
  gap: var(--chatom-spacing-2, 0.5rem);
  inline-size: 100%;
  padding: var(--chatom-spacing-2, 0.5rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 6px);
  background: var(--chatom-color-surface, #fff);
  color: inherit;
  font: inherit;
  text-align: start;
  cursor: pointer;
}

.chatom-forum-search__result-button:hover {
  background: var(--chatom-color-surface-hover, #f3f4f6);
}

.chatom-forum-search__accepted {
  color: var(--chatom-color-online, #16a34a);
  font-weight: var(--chatom-font-weight-semibold, 600);
}

.chatom-forum-search__snippet {
  overflow-wrap: anywhere;
}

.chatom-forum-search__error {
  margin: 0;
  color: var(--chatom-color-danger, #dc2626);
}
</style>
