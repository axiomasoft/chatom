import { describe, expect, it, vi } from "vitest";
import { defineComponent, h } from "vue";
import { mount } from "@vue/test-utils";
import { createForumSearch, ForumPlugin, useForumSearch } from "../index.js";
import { makeFetch, makeForum, page } from "./helpers.js";
import type { ForumClient } from "../../headless/client.js";

function hit(messageId: string) {
  return { message_id: messageId, channel_id: "c", author_id: "u", is_accepted: false, snippet: "match" };
}

describe("forum search", () => {
  it("retains facets while appending pages, stops at the end and replaces results for a new query", async () => {
    const { fetch, calls } = makeFetch([
      { json: page([hit("a")], "NEXT") },
      { json: page([hit("b")]) },
      { json: page([hit("c")]) },
    ]);
    const search = createForumSearch(makeForum(fetch));
    expect(await search.loadMore()).toBe(false);
    await search.search({ q: "first", category: "help", sort: "recent" });
    expect(search.hasMore.value).toBe(true);
    expect(await search.loadMore()).toBe(true);
    expect(search.results.value.map((result) => result.message_id)).toEqual(["a", "b"]);
    expect(search.hasMore.value).toBe(false);
    expect(await search.loadMore()).toBe(false);
    const next = new URL(required(calls[1]).url);
    expect(next.searchParams.get("q")).toBe("first");
    expect(next.searchParams.get("category")).toBe("help");
    expect(next.searchParams.get("cursor")).toBe("NEXT");
    await search.search({ q: "replacement", sort: "relevance" });
    expect(search.results.value.map((result) => result.message_id)).toEqual(["c"]);
    expect(search.hasMore.value).toBe(false);
    expect(new URL(required(calls[2]).url).searchParams.has("cursor")).toBe(false);
  });

  it("keeps prior results on failure and clears the error on a successful retry", async () => {
    const { fetch } = makeFetch([
      { json: page([hit("a")], "NEXT") },
      { status: 503, json: {} },
      { json: page([]) },
      { status: 403, json: {} },
      { json: page([hit("b")]) },
    ]);
    const search = createForumSearch(makeForum(fetch));
    await search.search();
    expect(await search.loadMore()).toBe(false);
    expect(search.error.value).not.toBeNull();
    expect(search.results.value.map((result) => result.message_id)).toEqual(["a"]);
    expect(search.loading.value).toBe(false);
    expect(search.hasMore.value).toBe(true);
    expect(await search.loadMore()).toBe(false);
    expect(search.error.value).toBeNull();
    expect(search.hasMore.value).toBe(false);
    await search.search({ q: "denied" });
    expect(search.error.value).not.toBeNull();
    expect(search.loading.value).toBe(false);
    await search.search({ q: "retry" });
    expect(search.error.value).toBeNull();
    expect(search.results.value.map((result) => result.message_id)).toEqual(["b"]);
  });

  it("does not issue another loadMore while a page is pending", async () => {
    const { fetch } = makeFetch([{ json: page([hit("a")], "NEXT") }]);
    const forum = makeForum(fetch);
    const search = createForumSearch(forum);
    await search.search({ q: "query" });
    let release: ((value: Awaited<ReturnType<ForumClient["search"]>>) => void) | undefined;
    const request = vi.spyOn(forum, "search").mockImplementation(() => new Promise((resolve) => { release = resolve; }));
    const pending = search.loadMore();
    expect(search.loading.value).toBe(true);
    expect(await search.loadMore()).toBe(false);
    expect(request).toHaveBeenCalledOnce();
    required(release)(page([hit("b")]) as Awaited<ReturnType<ForumClient["search"]>>);
    expect(await pending).toBe(true);
    expect(search.loading.value).toBe(false);
  });

  it("uses the app-installed forum client through the public composable", async () => {
    const { fetch, calls } = makeFetch([{ json: page([hit("injected")]) }]);
    const forum = makeForum(fetch);
    const Host = defineComponent({
      setup() {
        const search = useForumSearch();
        return () => h("button", { onClick: () => void search.search({ q: "injected" }) }, search.results.value.map((result) => result.message_id).join(","));
      },
    });
    const wrapper = mount(Host, { global: { plugins: [[ForumPlugin, { client: forum }]] } });
    await wrapper.get("button").trigger("click");
    await vi.waitFor(() => { expect(wrapper.text()).toBe("injected"); });
    expect(new URL(required(calls[0]).url).searchParams.get("q")).toBe("injected");
    wrapper.unmount();
  });

  it("discards stale out-of-order search responses", async () => {
    let resolveFirst!: (value: Awaited<ReturnType<ForumClient["search"]>>) => void;
    let resolveSecond!: (value: Awaited<ReturnType<ForumClient["search"]>>) => void;
    const { fetch } = makeFetch([]);
    const forum = makeForum(fetch);
    vi.spyOn(forum, "search")
      .mockImplementationOnce(() => new Promise((r) => { resolveFirst = r; }))
      .mockImplementationOnce(() => new Promise((r) => { resolveSecond = r; }));

    const search = createForumSearch(forum);
    const first = search.search({ q: "stale" });
    const second = search.search({ q: "fresh" });

    resolveSecond(page([hit("new")]) as Awaited<ReturnType<ForumClient["search"]>>);
    await second;
    resolveFirst(page([hit("old")]) as Awaited<ReturnType<ForumClient["search"]>>);
    await first;

    expect(search.results.value.map((r) => r.message_id)).toEqual(["new"]);
    expect(search.loading.value).toBe(false);
  });
});

function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
