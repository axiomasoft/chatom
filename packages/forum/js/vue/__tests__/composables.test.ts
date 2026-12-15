/**
 * Forum Vue composables over a real (fetch-stubbed) `ForumClient`.
 *
 * Uses the `create*` cores (client-injected) inside an `effectScope` so the
 * onMounted/onScopeDispose lifecycle hooks bind without a full component mount —
 * the same pattern `@axiomasoft/chatom/vue` uses to unit-test composables. Covers the topic
 * feed (list + cursor load-more + reactive sort), the topic view (posts +
 * load-more + reply), the OPTIMISTIC vote (patch then reconcile, and rollback on
 * error), accept, create-topic and taxonomy.
 */
import { describe, expect, it } from "vitest";
import { effectScope, nextTick, ref } from "vue";
import {
  createAcceptAnswer,
  createCreateTopic,
  createForumTaxonomy,
  createForumTopic,
  createForumTopics,
  createForumVote,
} from "../index.js";
import {
  collection,
  flush,
  makeFetch,
  makeForum,
  page,
  post,
  topic,
  topicView,
} from "./helpers.js";

/** Run a factory inside an effect scope so lifecycle hooks bind + tear down. */
function inScope<T>(fn: () => T): { value: T; stop: () => void } {
  const scope = effectScope();
  const value = scope.run(fn) as T;
  return { value, stop: () => { scope.stop(); } };
}

describe("useForumTopics", () => {
  it("loads the first page and pages via the cursor", async () => {
    const { fetch, calls } = makeFetch([
      { json: page([topic({ slug: "a" })], "CUR") },
      { json: page([topic({ slug: "b" })], null) },
    ]);
    const forum = makeForum(fetch);
    const { value: feed, stop } = inScope(() =>
      createForumTopics(forum, { sort: "hot", immediate: false }),
    );

    await feed.reload();
    expect(feed.topics.value.map((t) => t.slug)).toEqual(["a"]);
    expect(feed.hasMore.value).toBe(true);

    const more = await feed.loadMore();
    expect(more).toBe(true);
    expect(feed.topics.value.map((t) => t.slug)).toEqual(["a", "b"]);
    expect(feed.hasMore.value).toBe(false);

    // The sort filter went out on the wire.
    expect(new URL(required(calls[0]).url).searchParams.get("sort")).toBe("hot");
    stop();
  });

  it("treats omitted meta.next_cursor as having no more pages", async () => {
    const { fetch } = makeFetch([
      { json: { data: [topic({ slug: "only" })], meta: {} } },
    ]);
    const forum = makeForum(fetch);
    const { value: feed, stop } = inScope(() =>
      createForumTopics(forum, { immediate: false }),
    );
    await feed.reload();
    expect(feed.topics.value.map((t) => t.slug)).toEqual(["only"]);
    expect(feed.hasMore.value).toBe(false);
    stop();
  });

  it("reloads the first page when a reactive filter changes", async () => {
    const category = ref<string | undefined>(undefined);
    const { fetch, calls } = makeFetch([
      { json: page([topic({ slug: "all" })]) },
      { json: page([topic({ slug: "help-only" })]) },
    ]);
    const forum = makeForum(fetch);
    const { value: feed, stop } = inScope(() =>
      createForumTopics(forum, { category, immediate: false }),
    );
    await feed.reload();

    category.value = "help";
    await nextTick();
    await flush();

    expect(new URL(required(calls[1]).url).searchParams.get("category")).toBe("help");
    expect(feed.topics.value.map((t) => t.slug)).toEqual(["help-only"]);
    stop();
  });
});

describe("useForumTopic", () => {
  it("loads the topic + first post page and appends more", async () => {
    const t = topic({ slug: "q", first_message_id: "m-1" });
    const { fetch } = makeFetch([
      { json: topicView(t, [post({ id: "m-1" })], "CUR") },
      { json: topicView(t, [post({ id: "m-2" })], null) },
    ]);
    const forum = makeForum(fetch);
    const { value: view, stop } = inScope(() => createForumTopic(forum, "q"));
    await flush();

    expect(view.topic.value?.slug).toBe("q");
    expect(view.posts.value.map((p) => p.id)).toEqual(["m-1"]);
    expect(view.hasMore.value).toBe(true);

    await view.loadMore();
    expect(view.posts.value.map((p) => p.id)).toEqual(["m-1", "m-2"]);
    stop();
  });

  it("reply posts to the channel and appends the created post", async () => {
    const t = topic({ slug: "q", channel_id: "01C" });
    const { fetch, calls } = makeFetch([
      { json: topicView(t, [post({ id: "m-1" })]) },
      { json: post({ id: "m-2", body: "my reply" }) },
    ]);
    const forum = makeForum(fetch);
    const { value: view, stop } = inScope(() => createForumTopic(forum, "q"));
    await flush();

    const created = await view.reply("my reply");
    expect(created.id).toBe("m-2");
    expect(view.posts.value.map((p) => p.id)).toEqual(["m-1", "m-2"]);

    const send = calls.find((c) => c.method === "POST");
    expect(required(send).url).toContain("/channels/01C/messages");
    expect(required(send).url).toContain("space=forum");
    expect(required(send).body.body).toBe("my reply");
    stop();
  });
});

describe("useForumVote (optimistic)", () => {
  it("patches myVote + score locally, then reconciles from the response", async () => {
    const t = topic({ slug: "q" });
    const target = post({
      id: "m-1",
      extra: {
        vote: { score: 5, up_count: 5, down_count: 0 },
        is_accepted: false,
      },
      viewer_state: null,
    });
    const { fetch } = makeFetch([
      { json: topicView(t, [target]) },
      // Server reconciles to a slightly different score to prove reconcile wins.
      { json: { vote: { myVote: 1, score: 7, up_count: 7, down_count: 0 } } },
    ]);
    const forum = makeForum(fetch);
    const { value: view, stop } = inScope(() => createForumTopic(forum, "q"));
    await flush();

    const voter = createForumVote(forum, view.applyVoteProjection);
    const current = () => required(view.posts.value.find((p) => p.id === "m-1"));

    const promise = voter.vote(current(), 1);
    // Optimistic: my ballot up, score 5 → 6, BEFORE the POST settles.
    await nextTick();
    expect(current().viewer_state?.vote?.myVote).toBe(1);
    expect(current().extra?.vote.score).toBe(6);

    await promise;
    // Reconciled to the authoritative server projection (7).
    expect(current().extra?.vote.score).toBe(7);
    expect(current().viewer_state?.vote?.myVote).toBe(1);
    stop();
  });

  it("keeps the vote when the same desired direction is sent again", async () => {
    const t = topic({ slug: "q" });
    const target = post({
      id: "m-1",
      extra: {
        vote: { score: 1, up_count: 1, down_count: 0 },
        is_accepted: false,
      },
      viewer_state: { vote: { myVote: 1 } },
    });
    const { fetch, calls } = makeFetch([
      { json: topicView(t, [target]) },
      { json: { vote: { myVote: 1, score: 1, up_count: 1, down_count: 0 } } },
    ]);
    const forum = makeForum(fetch);
    const { value: view, stop } = inScope(() => createForumTopic(forum, "q"));
    await flush();

    const voter = createForumVote(forum, view.applyVoteProjection);
    const current = () => required(view.posts.value.find((p) => p.id === "m-1"));

    await voter.vote(current(), 1);
    await flush();

    // The wire value is the desired ballot, even on a retry.
    const votePost = calls.find((c) => c.url.includes("/vote"));
    expect(required(votePost).body.value).toBe(1);
    expect(current().viewer_state?.vote?.myVote).toBe(1);
    expect(current().extra?.vote.score).toBe(1);
    stop();
  });

  it("rolls back the optimistic patch on error", async () => {
    const t = topic({ slug: "q" });
    const target = post({
      id: "m-1",
      extra: {
        vote: { score: 2, up_count: 2, down_count: 0 },
        is_accepted: false,
      },
      viewer_state: null,
    });
    const { fetch } = makeFetch([
      { json: topicView(t, [target]) },
      {
        status: 500,
        json: {
          type: "urn:chatom:problem:boom",
          code: "boom",
          title: "Failure",
          status: 400,
          detail: "server error",
          instance: "/chatom",
        },
      },
    ]);
    const forum = makeForum(fetch);
    const { value: view, stop } = inScope(() => createForumTopic(forum, "q"));
    await flush();

    const voter = createForumVote(forum, view.applyVoteProjection);
    const current = () => required(view.posts.value.find((p) => p.id === "m-1"));

    await voter.vote(current(), 1);
    await flush();

    // Rolled back to the pre-vote state (score 2, no ballot).
    expect(current().extra?.vote.score).toBe(2);
    expect(current().viewer_state?.vote).toBeUndefined();
    expect(voter.error.value).not.toBeNull();
    stop();
  });
});

describe("useAcceptAnswer", () => {
  it("accepts a post and marks it in the list", async () => {
    const t = topic({ slug: "q", accepted_message_id: null });
    const { fetch, calls } = makeFetch([
      { json: topicView(t, [post({ id: "m-1" }), post({ id: "m-2" })]) },
      { json: topic({ slug: "q", accepted_message_id: "m-2" }) },
    ]);
    const forum = makeForum(fetch);
    const { value: view, stop } = inScope(() => createForumTopic(forum, "q"));
    await flush();

    const acceptor = createAcceptAnswer(forum, view.markAccepted);
    await acceptor.accept("q", "m-2");

    const m2 = required(view.posts.value.find((p) => p.id === "m-2"));
    const m1 = required(view.posts.value.find((p) => p.id === "m-1"));
    expect(m2.extra?.is_accepted).toBe(true);
    expect(m1.extra?.is_accepted).toBe(false);
    expect(view.topic.value?.accepted_message_id).toBe("m-2");
    expect(required(calls.find((c) => c.url.includes("/accept"))).body.message_id).toBe(
      "m-2",
    );
    stop();
  });
});

describe("useCreateTopic + useForumTaxonomy", () => {
  it("creates a topic and returns it", async () => {
    const { fetch, calls } = makeFetch([
      { json: topic({ slug: "new-topic" }) },
    ]);
    const forum = makeForum(fetch);
    const { value: creator, stop } = inScope(() => createCreateTopic(forum));

    const created = await creator.create({ title: "New topic", body: "hi" });
    expect(created.slug).toBe("new-topic");
    expect(required(calls[0]).body.title).toBe("New topic");
    stop();
  });

  it("loads categories and tags", async () => {
    const { fetch } = makeFetch([
      { json: collection([{ id: "c1", slug: "help", title: "Help" }]) },
      { json: collection([{ id: "t1", slug: "bug", title: "Bug" }]) },
    ]);
    const forum = makeForum(fetch);
    const { value: tax, stop } = inScope(() => createForumTaxonomy(forum));
    await tax.reload();

    expect(tax.categories.value.map((c) => c.slug)).toEqual(["help"]);
    expect(tax.tags.value.map((t) => t.slug)).toEqual(["bug"]);
    stop();
  });
});

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
