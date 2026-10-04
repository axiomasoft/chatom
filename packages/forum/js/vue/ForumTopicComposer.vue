<script setup lang="ts">
/**
 * `ForumTopicComposer` (F2) — the create-topic form: a title, a body, a category
 * select and a tag multiselect. Submits via {@link useCreateTopic} and emits the
 * created topic's slug so the host can navigate to it. Category/tag options come
 * from {@link useForumTaxonomy}.
 *
 * Sends a PLAIN `body` (a rich editor is out of scope for F2); the created topic's
 * first post is the message. Tokens only (`--chatom-*`), light/dark aware.
 */
import { computed, ref } from "vue";
import { useCreateTopic } from "./useCreateTopic.js";
import { useForumTaxonomy } from "./useForumTaxonomy.js";

const emit = defineEmits</** Fired with the created topic's slug after a successful create. */
(event: "created", slug: string) => void>();

const title = ref("");
const body = ref("");
const category = ref<string | undefined>(undefined);
const selectedTags = ref<string[]>([]);

const { categories, tags } = useForumTaxonomy();
const { create, creating, error } = useCreateTopic();

const canSubmit = computed(
  () => title.value.trim().length > 0 && body.value.trim().length > 0,
);

async function submit(): Promise<void> {
  if (!canSubmit.value || creating.value) {
    return;
  }
  const topic = await create({
    title: title.value.trim(),
    body: body.value.trim(),
    ...(category.value !== undefined ? { category: category.value } : {}),
    ...(selectedTags.value.length > 0 ? { tags: selectedTags.value } : {}),
  });
  emit("created", topic.slug);
  title.value = "";
  body.value = "";
  category.value = undefined;
  selectedTags.value = [];
}
</script>

<template>
  <form
    class="chatom-forum-composer"
    data-testid="forum-topic-composer"
    @submit.prevent="submit"
  >
    <label class="chatom-forum-composer__field">
      <span class="chatom-forum-composer__label">Title</span>
      <input
        v-model="title"
        type="text"
        class="chatom-forum-composer__input"
        placeholder="What's your question?"
        data-testid="forum-composer-title"
      >
    </label>

    <label class="chatom-forum-composer__field">
      <span class="chatom-forum-composer__label">Body</span>
      <textarea
        v-model="body"
        rows="5"
        class="chatom-forum-composer__input"
        placeholder="Describe it…"
        data-testid="forum-composer-body"
      />
    </label>

    <label class="chatom-forum-composer__field">
      <span class="chatom-forum-composer__label">Category</span>
      <select
        v-model="category"
        class="chatom-forum-composer__input"
        data-testid="forum-composer-category"
      >
        <option :value="undefined">None</option>
        <option
          v-for="c in categories"
          :key="c.id"
          :value="c.slug"
        >
          {{ c.title }}
        </option>
      </select>
    </label>

    <label class="chatom-forum-composer__field">
      <span class="chatom-forum-composer__label">Tags</span>
      <select
        v-model="selectedTags"
        multiple
        class="chatom-forum-composer__input chatom-forum-composer__multiselect"
        data-testid="forum-composer-tags"
      >
        <option
          v-for="t in tags"
          :key="t.id"
          :value="t.slug"
        >
          {{ t.title }}
        </option>
      </select>
    </label>

    <p
      v-if="error"
      class="chatom-forum-composer__error"
      role="alert"
      data-testid="forum-composer-error"
    >
      Failed to create the topic.
    </p>

    <button
      type="submit"
      class="chatom-forum-composer__submit"
      :disabled="!canSubmit || creating"
      data-testid="forum-composer-submit"
    >
      {{ creating ? "Creating…" : "Create topic" }}
    </button>
  </form>
</template>

<style>
.chatom-forum-composer {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-3, 0.75rem);
  color: var(--chatom-color-text, #111);
  font-family: var(--chatom-font-sans, system-ui, sans-serif);
}

.chatom-forum-composer__field {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-1, 0.25rem);
}

.chatom-forum-composer__label {
  font-size: var(--chatom-font-size-xs, 0.75rem);
  color: var(--chatom-color-text-muted, #666);
}

.chatom-forum-composer__input {
  inline-size: 100%;
  padding: var(--chatom-spacing-2, 0.5rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 6px);
  background: var(--chatom-color-surface, #fff);
  color: var(--chatom-color-text, #111);
  font: inherit;
}

.chatom-forum-composer__multiselect {
  min-block-size: 5rem;
}

.chatom-forum-composer__error {
  margin: 0;
  color: var(--chatom-color-danger, #dc2626);
  font-size: var(--chatom-font-size-sm, 0.8125rem);
}

.chatom-forum-composer__submit {
  align-self: flex-start;
  padding: var(--chatom-spacing-2, 0.5rem) var(--chatom-spacing-4, 1rem);
  border: none;
  border-radius: var(--chatom-radius-sm, 6px);
  background: var(--chatom-color-primary, #2563eb);
  color: var(--chatom-color-text-on-primary, #fff);
  font: inherit;
  cursor: pointer;
}

.chatom-forum-composer__submit:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}
</style>
