<script setup lang="ts">
/**
 * `ForumTopicList` (F2) — the topic feed: sort tabs (hot/top/latest/new), a
 * category + tag filter, and topic rows (title, author, reply/vote counts, an
 * UNREAD badge from `viewer_state.read`, a SOLVED badge from
 * `accepted_message_id`), plus a cursor "load more".
 *
 * Data comes from {@link useForumTopics} (list + cursor + reactive filters). The
 * sort/category/tag selection lives in local refs threaded reactively into the
 * composable, so switching a tab or a filter re-loads the first page. Taxonomy for
 * the filter dropdowns comes from {@link useForumTaxonomy}. Interactive elements
 * carry `data-testid` for later Playwright.
 *
 * Styling is strictly `@axiomasoft/chatom/vue` design tokens (`--chatom-*`) — light/dark aware
 * with no theme of its own. No `v-html`.
 */
import { computed, ref } from "vue";
import type { ForumFeedSort, ForumTopic } from "../core/types.js";
import { useForumTopics } from "./useForumTopics.js";
import { useForumTaxonomy } from "./useForumTaxonomy.js";

const emit = defineEmits</** Fired when a topic row is activated, with its slug. */
(event: "open-topic", slug: string) => void>();

const SORTS: readonly { value: ForumFeedSort; label: string }[] = [
  { value: "hot", label: "Hot" },
  { value: "top", label: "Top" },
  { value: "latest", label: "Latest" },
  { value: "new", label: "New" },
];

const sort = ref<ForumFeedSort>("hot");
const category = ref<string | undefined>(undefined);
const tag = ref<string | undefined>(undefined);

const { categories, tags } = useForumTaxonomy();
const { topics, loading, hasMore, error, loadMore } = useForumTopics({
  sort,
  category,
  tag,
});

function selectSort(value: ForumFeedSort): void {
  sort.value = value;
}

/** The topic is unread when its sparse `viewer_state.read` block is present. */
function isUnread(topic: ForumTopic): boolean {
  return topic.viewer_state?.read != null;
}

function unreadCount(topic: ForumTopic): number {
  return topic.viewer_state?.read.unread_count ?? 0;
}

/**
 * A topic's display title. The `ForumTopicResource` carries no top-level `title`
 * (the slug is derived from it); a host that stores the title under `seo_meta.title`
 * gets it, otherwise the slug is the readable fallback.
 */
function titleOf(topic: ForumTopic): string {
  const seoTitle = !Array.isArray(topic.seo_meta)
    ? topic.seo_meta?.title
    : undefined;
  return typeof seoTitle === "string" && seoTitle.length > 0
    ? seoTitle
    : topic.slug;
}

/** The topic is solved when it points at an accepted answer. */
function isSolved(topic: ForumTopic): boolean {
  return topic.accepted_message_id != null;
}

const hasTopics = computed(() => topics.value.length > 0);
</script>

<template>
  <section
    class="chatom-forum-list"
    data-testid="forum-topic-list"
  >
    <div
      class="chatom-forum-list__tabs"
      role="tablist"
      aria-label="Sort topics"
    >
      <button
        v-for="option in SORTS"
        :key="option.value"
        type="button"
        role="tab"
        class="chatom-forum-list__tab"
        :class="{ 'chatom-forum-list__tab--active': sort === option.value }"
        :aria-selected="sort === option.value"
        :data-testid="`forum-sort-${option.value}`"
        @click="selectSort(option.value)"
      >
        {{ option.label }}
      </button>
    </div>

    <div class="chatom-forum-list__filters">
      <label class="chatom-forum-list__filter">
        <span class="chatom-forum-list__filter-label">Category</span>
        <select
          v-model="category"
          class="chatom-forum-list__select"
          data-testid="forum-filter-category"
        >
          <option :value="undefined">All</option>
          <option
            v-for="c in categories"
            :key="c.id"
            :value="c.slug"
          >
            {{ c.title }}
          </option>
        </select>
      </label>

      <label class="chatom-forum-list__filter">
        <span class="chatom-forum-list__filter-label">Tag</span>
        <select
          v-model="tag"
          class="chatom-forum-list__select"
          data-testid="forum-filter-tag"
        >
          <option :value="undefined">All</option>
          <option
            v-for="t in tags"
            :key="t.id"
            :value="t.slug"
          >
            {{ t.title }}
          </option>
        </select>
      </label>
    </div>

    <p
      v-if="error"
      class="chatom-forum-list__error"
      role="alert"
      data-testid="forum-list-error"
    >
      Failed to load topics.
    </p>

    <ul
      class="chatom-forum-list__rows"
      role="list"
    >
      <li
        v-for="topic in topics"
        :key="topic.channel_id"
        class="chatom-forum-list__row"
        :class="{ 'chatom-forum-list__row--unread': isUnread(topic) }"
      >
        <button
          type="button"
          class="chatom-forum-list__row-button"
          :data-testid="`forum-topic-row-${topic.slug}`"
          @click="emit('open-topic', topic.slug)"
        >
          <span class="chatom-forum-list__row-main">
            <span class="chatom-forum-list__title">
              {{ titleOf(topic) }}
            </span>
            <span class="chatom-forum-list__badges">
              <span
                v-if="isUnread(topic)"
                class="chatom-forum-list__badge chatom-forum-list__badge--unread"
                data-testid="forum-badge-unread"
                :title="`${unreadCount(topic)} unread`"
              >
                {{ unreadCount(topic) || "New" }}
              </span>
              <span
                v-if="isSolved(topic)"
                class="chatom-forum-list__badge chatom-forum-list__badge--solved"
                data-testid="forum-badge-solved"
              >
                Solved
              </span>
            </span>
          </span>

          <span class="chatom-forum-list__meta">
            <span
              class="chatom-forum-list__stat"
              data-testid="forum-reply-count"
            >
              {{ topic.view_count }} views
            </span>
            <span
              v-if="topic.tags && topic.tags.length > 0"
              class="chatom-forum-list__tags"
            >
              <span
                v-for="t in topic.tags"
                :key="t.id"
                class="chatom-forum-list__tag"
              >{{ t.title }}</span>
            </span>
          </span>
        </button>
      </li>
    </ul>

    <p
      v-if="!hasTopics && !loading"
      class="chatom-forum-list__empty"
      data-testid="forum-list-empty"
    >
      No topics yet.
    </p>

    <button
      v-if="hasMore"
      type="button"
      class="chatom-forum-list__more"
      :disabled="loading"
      data-testid="forum-load-more"
      @click="loadMore()"
    >
      {{ loading ? "Loading…" : "Load more" }}
    </button>
  </section>
</template>

<style>
.chatom-forum-list {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-3, 0.75rem);
  color: var(--chatom-color-text, #111);
  font-family: var(--chatom-font-sans, system-ui, sans-serif);
}

.chatom-forum-list__tabs {
  display: flex;
  gap: var(--chatom-spacing-1, 0.25rem);
  border-bottom: 1px solid var(--chatom-color-border, #ccc);
}

.chatom-forum-list__tab {
  padding: var(--chatom-spacing-2, 0.5rem) var(--chatom-spacing-3, 0.75rem);
  border: none;
  border-bottom: 2px solid transparent;
  background: transparent;
  color: var(--chatom-color-text-muted, #666);
  font: inherit;
  cursor: pointer;
}

.chatom-forum-list__tab:hover {
  color: var(--chatom-color-text, #111);
}

.chatom-forum-list__tab--active {
  color: var(--chatom-color-primary, #2563eb);
  border-bottom-color: var(--chatom-color-primary, #2563eb);
  font-weight: var(--chatom-font-weight-semibold, 600);
}

.chatom-forum-list__filters {
  display: flex;
  gap: var(--chatom-spacing-3, 0.75rem);
  flex-wrap: wrap;
}

.chatom-forum-list__filter {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-1, 0.25rem);
  font-size: var(--chatom-font-size-xs, 0.75rem);
  color: var(--chatom-color-text-muted, #666);
}

.chatom-forum-list__select {
  padding: var(--chatom-spacing-1, 0.25rem) var(--chatom-spacing-2, 0.5rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 6px);
  background: var(--chatom-color-surface, #fff);
  color: var(--chatom-color-text, #111);
  font: inherit;
}

.chatom-forum-list__rows {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-2, 0.5rem);
}

.chatom-forum-list__row {
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-md, 10px);
  background: var(--chatom-color-surface, #fff);
}

.chatom-forum-list__row--unread {
  border-inline-start: 3px solid var(--chatom-color-unread, #2563eb);
}

.chatom-forum-list__row-button {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-1, 0.25rem);
  inline-size: 100%;
  padding: var(--chatom-spacing-3, 0.75rem);
  border: none;
  background: transparent;
  color: inherit;
  font: inherit;
  text-align: start;
  cursor: pointer;
}

.chatom-forum-list__row-button:hover {
  background: var(--chatom-color-surface-hover, #f3f4f6);
}

.chatom-forum-list__row-main {
  display: flex;
  align-items: center;
  gap: var(--chatom-spacing-2, 0.5rem);
  justify-content: space-between;
}

.chatom-forum-list__title {
  font-weight: var(--chatom-font-weight-medium, 500);
}

.chatom-forum-list__badges {
  display: inline-flex;
  gap: var(--chatom-spacing-1, 0.25rem);
}

.chatom-forum-list__badge {
  padding: 0 var(--chatom-spacing-2, 0.5rem);
  border-radius: var(--chatom-radius-full, 9999px);
  font-size: var(--chatom-font-size-xs, 0.75rem);
  line-height: 1.6;
}

.chatom-forum-list__badge--unread {
  background: var(--chatom-color-unread, #2563eb);
  color: var(--chatom-color-text-on-primary, #fff);
}

.chatom-forum-list__badge--solved {
  background: var(--chatom-color-online, #16a34a);
  color: var(--chatom-color-text-on-primary, #fff);
}

.chatom-forum-list__meta {
  display: flex;
  align-items: center;
  gap: var(--chatom-spacing-3, 0.75rem);
  color: var(--chatom-color-text-muted, #666);
  font-size: var(--chatom-font-size-xs, 0.75rem);
}

.chatom-forum-list__tags {
  display: inline-flex;
  gap: var(--chatom-spacing-1, 0.25rem);
}

.chatom-forum-list__tag {
  padding: 0 var(--chatom-spacing-2, 0.5rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 6px);
}

.chatom-forum-list__error {
  margin: 0;
  color: var(--chatom-color-danger, #dc2626);
  font-size: var(--chatom-font-size-sm, 0.8125rem);
}

.chatom-forum-list__empty {
  margin: 0;
  color: var(--chatom-color-text-muted, #666);
}

.chatom-forum-list__more {
  align-self: center;
  padding: var(--chatom-spacing-2, 0.5rem) var(--chatom-spacing-4, 1rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 6px);
  background: var(--chatom-color-surface, #fff);
  color: inherit;
  font: inherit;
  cursor: pointer;
}

.chatom-forum-list__more:disabled {
  opacity: 0.6;
  cursor: progress;
}
</style>
