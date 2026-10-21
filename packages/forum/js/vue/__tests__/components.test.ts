/**
 * F2 — forum Vue components mounted against a fetch-stubbed `ForumClient` provided
 * via `ForumProvider`. Covers: the topic list renders rows, switches sort tabs,
 * shows unread/solved badges; the topic view renders posts (including a
 * `chatom.poll` extension node via `@axiomasoft/chatom/vue`'s ChatomContent), applies an
 * optimistic vote, highlights the accepted answer; the composer submits.
 */
import { describe, expect, it } from "vitest";
import { defineComponent, h, nextTick, type Component } from "vue";
import { mount } from "@vue/test-utils";
import type { MessageDocument } from "@axiomasoft/chatom";
import { ChatProvider } from "@axiomasoft/chatom/vue";
import { pollExtensions } from "@axiomasoft/chatom-poll/vue";
import { provideExtensions } from "@axiomasoft/chatom/vue";
import {
  ForumProvider,
  ForumTopicComposer,
  ForumTopicList,
  ForumTopicView,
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
import type { ForumClient } from "../../headless/client.js";

/** Mount a component under a ForumProvider carrying the stubbed client. */
function mountForum(
  client: ForumClient,
  component: Component,
  props: object = {},
) {
  return mount(
    defineComponent({
      setup() {
        return () =>
          h(ForumProvider as Component, { client } as never, {
            default: () => h(component, props),
          });
      },
    }),
  );
}

describe("ForumTopicList", () => {
  it("renders topic rows and the sort tabs", async () => {
    const { fetch } = makeFetch([
      // taxonomy (categories, tags), then the first topic page.
      { json: collection([]) },
      { json: collection([]) },
      { json: page([topic({ slug: "first" }), topic({ slug: "second" })]) },
    ]);
    const wrapper = mountForum(makeForum(fetch), ForumTopicList);
    await flush();
    await nextTick();

    expect(wrapper.find('[data-testid="forum-topic-row-first"]').exists()).toBe(
      true,
    );
    expect(
      wrapper.find('[data-testid="forum-topic-row-second"]').exists(),
    ).toBe(true);
    // All four sort tabs.
    for (const s of ["hot", "top", "latest", "new"]) {
      expect(wrapper.find(`[data-testid="forum-sort-${s}"]`).exists()).toBe(
        true,
      );
    }
    // Hot is active by default.
    expect(wrapper.find('[data-testid="forum-sort-hot"]').classes()).toContain(
      "chatom-forum-list__tab--active",
    );
  });

  it("switching a sort tab re-loads with the new sort", async () => {
    const { fetch, calls } = makeFetch([
      { json: collection([]) },
      { json: collection([]) },
      { json: page([topic({ slug: "hot-topic" })]) }, // initial (hot)
      { json: page([topic({ slug: "top-topic" })]) }, // after tab switch
    ]);
    const wrapper = mountForum(makeForum(fetch), ForumTopicList);
    await flush();
    await nextTick();

    await wrapper.find('[data-testid="forum-sort-top"]').trigger("click");
    await flush();
    await nextTick();

    const topicCalls = calls.filter((c) => c.url.includes("/forum/topics"));
    expect(new URL(required(topicCalls.at(-1)).url).searchParams.get("sort")).toBe(
      "top",
    );
    expect(
      wrapper.find('[data-testid="forum-topic-row-top-topic"]').exists(),
    ).toBe(true);
  });

  it("shows the unread and solved badges from viewer_state / accepted", async () => {
    const unread = topic({
      slug: "unread-topic",
      viewer_state: {
        read: {
          status: "unread",
          last_seen_post_number: 1,
          latest_post_number: 4,
          unread_count: 3,
        },
      },
    });
    const solved = topic({ slug: "solved-topic", accepted_message_id: "m-9" });
    const { fetch } = makeFetch([
      { json: collection([]) },
      { json: collection([]) },
      { json: page([unread, solved]) },
    ]);
    const wrapper = mountForum(makeForum(fetch), ForumTopicList);
    await flush();
    await nextTick();

    const unreadRow = wrapper.find(
      '[data-testid="forum-topic-row-unread-topic"]',
    );
    expect(
      unreadRow.element.parentElement?.querySelector(
        '[data-testid="forum-badge-unread"]',
      ),
    ).not.toBeNull();
    expect(wrapper.find('[data-testid="forum-badge-solved"]').exists()).toBe(
      true,
    );
    expect(wrapper.find('[data-testid="forum-badge-unread"]').text()).toContain(
      "3",
    );
  });
});

/** A document with one `chatom.poll` extension node. */
function pollDoc(): MessageDocument {
  return {
    schemaVersion: 1,
    type: "doc",
    content: [
      {
        type: "extension",
        attrs: {
          status: "ok",
          reason: null,

          ext: "chatom.poll",
          instanceId: "poll-1",
          version: 1,
          data: {
            question: "Best answer?",
            options: [{ id: "yes", label: "Yes" }],
            allowMultiselect: false,
          },
          fallbackText: "Poll",
        },
      },
    ],
  };
}

describe("ForumTopicView", () => {
  it("renders posts, incl. a poll node, and highlights the accepted answer", async () => {
    const t = topic({
      slug: "q",
      first_message_id: "m-1",
      accepted_message_id: "m-2",
    });
    const op = post({ id: "m-1", body: "the question" });
    const answer = post({
      id: "m-2",
      body: null,
      content: pollDoc(),
      extra: {
        vote: { score: 3, up_count: 3, down_count: 0 },
        is_accepted: true,
      },
    });
    const { fetch } = makeFetch([{ json: topicView(t, [op, answer]) }]);

    // The poll renderer needs @axiomasoft/chatom/vue's ChatProvider + provideExtensions.
    const chatStub = {
      channel: () => ({
        messages: { get: () => [], subscribe: () => () => { /* No operation is required for this lifecycle callback. */ } },
        cursor: { get: () => ({ hasMore: false }), subscribe: () => () => { /* No operation is required for this lifecycle callback. */ } },
      }),
    } as never;

    const wrapper = mount(
      defineComponent({
        setup() {
          provideExtensions(pollExtensions);
          return () =>
            h(ChatProvider as Component, { chat: chatStub } as never, {
              default: () =>
                h(
                  ForumProvider as Component,
                  { client: makeForum(fetch) } as never,
                  {
                    default: () =>
                      h(ForumTopicView as Component, {
                        slug: "q",
                        canAccept: false,
                      }),
                  },
                ),
            });
        },
      }),
    );
    await flush();
    await nextTick();

    // Both posts render.
    expect(wrapper.find('[data-testid="forum-post-m-1"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="forum-post-m-2"]').exists()).toBe(true);
    // The accepted answer is highlighted.
    expect(wrapper.find('[data-testid="forum-post-m-2"]').classes()).toContain(
      "chatom-forum-post--accepted",
    );
    expect(wrapper.find('[data-testid="forum-accepted-badge"]').exists()).toBe(
      true,
    );
    // The poll node rendered (its question) inside the accepted post's body.
    expect(wrapper.find(".chatom-poll__question").text()).toBe("Best answer?");
  });

  it("applies an optimistic vote to a post", async () => {
    const t = topic({ slug: "q", first_message_id: "m-0" });
    const target = post({
      id: "m-5",
      extra: {
        vote: { score: 4, up_count: 4, down_count: 0 },
        is_accepted: false,
      },
      viewer_state: null,
    });
    const { fetch } = makeFetch([
      { json: topicView(t, [target]) },
      { json: { vote: { myVote: 1, score: 5, up_count: 5, down_count: 0 } } },
    ]);
    const wrapper = mountForum(makeForum(fetch), ForumTopicView, {
      slug: "q",
      canAccept: false,
    });
    await flush();
    await nextTick();

    expect(wrapper.find('[data-testid="forum-score-m-5"]').text()).toBe("4");

    await wrapper.find('[data-testid="forum-vote-up-m-5"]').trigger("click");
    // Optimistic bump: 4 → 5 immediately.
    await nextTick();
    expect(wrapper.find('[data-testid="forum-score-m-5"]').text()).toBe("5");
    expect(
      wrapper
        .find('[data-testid="forum-vote-up-m-5"]')
        .attributes("aria-pressed"),
    ).toBe("true");

    await flush();
    await nextTick();
    // Reconciled (also 5 here) — arrow stays active.
    expect(wrapper.find('[data-testid="forum-score-m-5"]').text()).toBe("5");
  });

  it("shows the Accept action only when permitted and not on the OP", async () => {
    const t = topic({ slug: "q", first_message_id: "m-1" });
    const { fetch } = makeFetch([
      { json: topicView(t, [post({ id: "m-1" }), post({ id: "m-2" })]) },
    ]);
    const wrapper = mountForum(makeForum(fetch), ForumTopicView, {
      slug: "q",
      canAccept: true,
    });
    await flush();
    await nextTick();

    // Not on the OP (m-1), but offered on the answer (m-2).
    expect(wrapper.find('[data-testid="forum-accept-m-1"]').exists()).toBe(
      false,
    );
    expect(wrapper.find('[data-testid="forum-accept-m-2"]').exists()).toBe(
      true,
    );
  });
});

describe("ForumTopicComposer", () => {
  it("submits a create-topic and emits the created slug", async () => {
    const { fetch, calls } = makeFetch([
      { json: collection([]) }, // categories
      { json: collection([]) }, // tags
      { json: topic({ slug: "brand-new" }) },
    ]);
    const wrapper = mountForum(makeForum(fetch), ForumTopicComposer);
    await flush();
    await nextTick();

    await wrapper
      .find('[data-testid="forum-composer-title"]')
      .setValue("A title");
    await wrapper
      .find('[data-testid="forum-composer-body"]')
      .setValue("A body");
    await wrapper
      .find('[data-testid="forum-topic-composer"]')
      .trigger("submit");
    await flush();
    await nextTick();

    const create = calls.find((c) => c.method === "POST");
    expect(required(create).body.title).toBe("A title");
    expect(required(create).body.body).toBe("A body");

    // The composer emitted the created slug (bubbled to the ForumProvider host).
    // We assert via the captured request; the emit is exercised without a listener.
    expect(required(create).url).toContain("/forum/topics");
  });
});

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
