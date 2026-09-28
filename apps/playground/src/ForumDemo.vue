<script setup lang="ts">
/**
 * Forum demo (slice F3) — the mock-backed `@axiomasoft/chatom-forum/vue` UI, mounted the same
 * way the chat playground mounts `@axiomasoft/chatom/vue`: an in-memory `ForumClient` (no
 * backend) provided via `<ForumProvider>`, plus a small dedicated `<ChatProvider>`
 * (the poll message's chat store) and a `provideExtensions({ 'chatom.poll':
 * PollRenderer })` registration so the inline `chatom.poll` node inside a post
 * renders as a real, votable poll (via `@axiomasoft/chatom/vue`'s `ChatomContent`).
 *
 * A tiny view state machine switches between:
 *  - the topic FEED (`ForumTopicList` — sort tabs, filters, rows), the create-topic
 *    composer (`ForumTopicComposer`) and the search box (`ForumSearch`);
 *  - a single TOPIC (`ForumTopicView` — posts, votes, accepted highlight, reply).
 *
 * Clicking a topic row opens it; "Back" returns to the feed; creating a topic or
 * opening a search hit navigates straight to that topic.
 */
import { computed, onMounted, ref } from "vue";
import { ChatProvider, provideExtensions } from "@axiomasoft/chatom/vue";
import { PollRenderer } from "@axiomasoft/chatom-poll/vue";
import {
  ForumProvider,
  ForumTopicList,
  ForumTopicView,
  ForumTopicComposer,
  ForumSearch,
} from "@axiomasoft/chatom-forum/vue";
import { createMockForum } from "./forumMock.js";

const mock = createMockForum();

// `@axiomasoft/chatom-forum`'s bundled type declarations declare `ForumClient` twice (the `.`
// barrel inlines it; `/vue`'s ForumProvider references the package's internal
// `./client`), so the two nominal classes clash on a private field. They ARE the
// same runtime class; this typed alias bridges the two declaration files so the
// single provider boundary type-checks. `ForumProviderClient` is the exact type
// ForumProvider's `client` prop expects.
type ForumProviderClient = InstanceType<
  typeof ForumProvider
>["$props"]["client"];
const forumClient = mock.client as unknown as ForumProviderClient;

// Register the published poll renderer so a `chatom.poll` node inside a forum post
// renders (and votes) inline. The poll's action target is threaded by ChatomContent.
provideExtensions({ "chatom.poll": PollRenderer });

type View = { name: "list" } | { name: "topic"; slug: string };
const view = ref<View>({ name: "list" });

function openTopic(slug: string): void {
  view.value = { name: "topic", slug };
}
function backToList(): void {
  view.value = { name: "list" };
}

const activeSlug = computed(() =>
  view.value.name === "topic" ? view.value.slug : null,
);

function onCreated(slug: string): void {
  openTopic(slug);
}

/** A search hit → open its topic (resolve the topic that owns the message). */
function onSearchResult(result: { channel_id: string }): void {
  const row = mock.db.rows.find((r) => r.topic.channel_id === result.channel_id);
  if (row) {
    openTopic(row.topic.slug);
  }
}

// Watch the poll message's channel so the inline poll's live aggregate resolves and
// its `extension.updated` echoes reach the store (needs an active subscription). We
// drive `mock.chat` DIRECTLY (not `useChatom()`), because ForumDemo's own component
// context sits ABOVE the poll `<ChatProvider>` in its template — so injecting here
// would resolve the wrong (outer chat-demo) store. `watch()` loads the first history
// page, which seeds the poll message + its resolved extensions[] into this store, so
// `useExtensionState(instanceId)` inside the renderer resolves live and votes apply.
onMounted(() => {
  const target = mock.pollTarget();
  if (target) {
    void mock.chat.channel(target.channelId).watch();
  }
});
</script>

<template>
  <!--
    The poll chat store + the forum client are both provided here. `ChatProvider`
    must wrap the subtree because the poll renderer votes through the chat store.
  -->
  <ChatProvider :chat="mock.chat">
    <ForumProvider :client="forumClient">
      <div class="forum-demo" data-testid="forum-demo">
        <!-- FEED -->
        <div v-if="view.name === 'list'" class="forum-demo__feed">
          <div class="forum-demo__main">
            <ForumTopicList @open-topic="openTopic" />
          </div>
          <aside class="forum-demo__aside">
            <div class="forum-demo__card">
              <h2 class="forum-demo__card-title">Search</h2>
              <ForumSearch @open-result="onSearchResult" />
            </div>
            <div class="forum-demo__card">
              <h2 class="forum-demo__card-title">Ask a question</h2>
              <ForumTopicComposer @created="onCreated" />
            </div>
          </aside>
        </div>

        <!-- TOPIC -->
        <div v-else class="forum-demo__topic">
          <button
            type="button"
            class="forum-demo__back"
            data-testid="forum-back"
            @click="backToList"
          >
            ← Back to topics
          </button>
          <ForumTopicView
            v-if="activeSlug"
            :key="activeSlug"
            :slug="activeSlug"
            :can-accept="true"
          />
        </div>
      </div>
    </ForumProvider>
  </ChatProvider>
</template>

<style>
.forum-demo {
  flex: 1 1 auto;
  min-height: 0;
  overflow: auto;
  padding: var(--chatom-spacing-4, 1rem);
  background: var(--chatom-color-bg, #fff);
  color: var(--chatom-color-text, #111);
}

.forum-demo__feed {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 22rem);
  gap: var(--chatom-spacing-4, 1rem);
  align-items: start;
}

@media (max-width: 60rem) {
  .forum-demo__feed {
    grid-template-columns: 1fr;
  }
}

.forum-demo__aside {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-4, 1rem);
}

.forum-demo__card {
  padding: var(--chatom-spacing-3, 0.75rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-md, 10px);
  background: var(--chatom-color-surface, #fff);
}

.forum-demo__card-title {
  margin: 0 0 var(--chatom-spacing-2, 0.5rem);
  font-size: var(--chatom-font-size-sm, 0.8125rem);
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--chatom-color-text-subtle, #888);
}

.forum-demo__topic {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-3, 0.75rem);
  max-inline-size: 52rem;
}

.forum-demo__back {
  align-self: flex-start;
  padding: var(--chatom-spacing-1, 0.25rem) var(--chatom-spacing-3, 0.75rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 6px);
  background: var(--chatom-color-surface, #fff);
  color: inherit;
  font: inherit;
  cursor: pointer;
}

.forum-demo__back:hover {
  background: var(--chatom-color-surface-hover, #f3f4f6);
}
</style>
