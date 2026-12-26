import { eventEnvelope } from "../../../../core/js/core/__tests__/eventEnvelope.js";
/**
 * Tests — `@axiomasoft/chatom-poll/vue` `PollRenderer`.
 *
 * Drives the renderer through the real SDK seams: `ChatomContent` walks a
 * `chatom.poll` extension node, `provideExtensions(pollExtensions)` registers the
 * renderer, and `useExtensionAction` dispatches the vote over a real `ChatomChat`
 * on the injectable-fetch + FakeTransport harness — so the optimistic →
 * POST → reconcile → own-echo-dedup machinery in `@axiomasoft/chatom` is exercised,
 * not mocked.
 *
 * Covers: rendering question + options + tally bars from config + aggregate;
 * clicking an option dispatches `act('vote', id)` and optimistically updates;
 * the actor's `voted` highlights after the REST response; a foreign
 * `extension.updated` moves the tallies live; multiselect allows multiple +
 * toggles; and a malformed/missing `data` degrades gracefully (never throws).
 */
import { describe, expect, it } from "vitest";
import { computed, defineComponent, h, nextTick, type Component } from "vue";
import { mount } from "@vue/test-utils";
import {
  channelName,
  type ChatomChat,
  type MessageDocument,
  type MessageExtension,
} from "@axiomasoft/chatom";
import {
  ChatProvider,
  ChatomContent,
  provideExtensions,
  useMessages,
} from "@axiomasoft/chatom/vue";
import { pollExtensions } from "../index.js";
import {
  makeChat,
  makeFetch,
  pollExtension,
  serverMessage,
} from "./helpers.js";

const CHANNEL = "c";
const MESSAGE = "m-1";
const INSTANCE = "poll-1";

/** A poll config snapshot (node `data`). */
function pollConfig(
  options: { id: string; label: string }[],
  allowMultiselect = false,
  question = "Lunch on Friday?",
): Record<string, unknown> {
  return { question, options, allowMultiselect };
}

/** A doc with one `chatom.poll` extension node carrying the given config. */
function pollDoc(config: Record<string, unknown>): MessageDocument {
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
          instanceId: INSTANCE,
          version: 1,
          data: config,
          fallbackText: "📊 Poll",
        },
      },
    ],
  };
}

/**
 * Mount `ChatomContent` (with the poll renderer registered) under `ChatProvider`,
 * threading the channel/message ids so the renderer's `useExtensionAction` resolves
 * its action target. The resolved aggregate `nodes` is derived REACTIVELY from
 * the live store (via `useMessages`), exactly as the real playground demo does — so
 * an optimistic apply, a REST reconcile and a foreign `extension.updated` broadcast
 * all flow through to the renderer.
 */
function mountPoll(chat: ChatomChat, doc: MessageDocument) {
  const Host = defineComponent({
    setup() {
      provideExtensions(pollExtensions);
      const messages = useMessages(() => CHANNEL);
      const nodes = computed<readonly MessageExtension[]>(() => {
        const message = messages.messages.value.find((m) => m.id === MESSAGE);
        return message?.nodes ?? [];
      });
      return () =>
        h(ChatomContent as Component, {
          doc,
          nodes: nodes.value,
          channelId: CHANNEL,
          messageId: MESSAGE,
        });
    },
  });
  return mount(
    defineComponent({
      setup() {
        return () =>
          h(ChatProvider as Component, { chat } as never, {
            default: () => h(Host),
          });
      },
    }),
  );
}

/** Seed the store with the poll message so `useExtensionState`/the action resolve it. */
function seed(chat: ChatomChat, aggregate: Record<string, unknown>): void {
  chat.store.upsertMessage(
    serverMessage({
      id: MESSAGE,
      channel_id: CHANNEL,
      nodes: [pollExtension(INSTANCE, aggregate)],
    }),
  );
}

describe("PollRenderer (chatom.poll) — render", () => {
  it("seeds a returning viewer's ballot and clears it when a fresh projection has no ballot", async () => {
    const config = pollConfig([{ id: "pizza", label: "Pizza" }]);
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "u-me" });
    const message = serverMessage({
      id: MESSAGE,
      nodes: [pollExtension(INSTANCE, { tallies: { pizza: 1 }, totalVotes: 1 })],
      viewer_state: { poll: { [INSTANCE]: { voted: true, option_ids: ["pizza"] } } },
    });
    chat.store.upsertMessage(message);
    const Host = defineComponent({ setup() {
      provideExtensions(pollExtensions);
      return () => h(ChatomContent, { doc: pollDoc(config), nodes: message.nodes, channelId: CHANNEL, messageId: MESSAGE });
    } });
    const wrapper = mount(defineComponent({ setup: () => () => h(ChatProvider, { chat }, { default: () => h(Host) }) }));
    expect(wrapper.find('[data-testid="poll-option-pizza"]').attributes("aria-checked")).toBe("true");
    chat.store.upsertMessage({ ...message, viewer_state: null });
    await nextTick();
    expect(wrapper.find('[data-testid="poll-option-pizza"]').attributes("aria-checked")).toBe("false");
    wrapper.unmount();
    chat.disconnect();
  });
  it("renders the question, each option, and tally bars from config + aggregate", () => {
    const config = pollConfig([
      { id: "pizza", label: "Pizza" },
      { id: "sushi", label: "Sushi" },
    ]);
    const aggregate = { tallies: { pizza: 3, sushi: 1 }, totalVotes: 4 };
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "u-me" });
    seed(chat, aggregate);

    const wrapper = mountPoll(chat, pollDoc(config));

    expect(wrapper.find(".chatom-poll__question").text()).toBe(
      "Lunch on Friday?",
    );
    const options = wrapper.findAll(".chatom-poll__option");
    expect(options).toHaveLength(2);

    const pizza = wrapper.find('[data-testid="poll-option-pizza"]');
    const sushi = wrapper.find('[data-testid="poll-option-sushi"]');
    // Single-select → radio role.
    expect(pizza.attributes("role")).toBe("radio");
    // Counts + percentages: pizza 3/4 = 75%, sushi 1/4 = 25%.
    expect(pizza.find('[data-testid="poll-count"]').text()).toContain("3");
    expect(pizza.find('[data-testid="poll-count"]').text()).toContain("75%");
    expect(sushi.find('[data-testid="poll-count"]').text()).toContain("25%");
    // The bar fill width tracks the percentage.
    expect(pizza.find(".chatom-poll__bar-fill").attributes("style")).toContain(
      "width: 75%",
    );
    // Total votes line.
    expect(wrapper.find('[data-testid="poll-total"]').text()).toBe("4 votes");
  });

  it("uses checkbox controls for a multiselect poll", () => {
    const config = pollConfig(
      [
        { id: "a", label: "A" },
        { id: "b", label: "B" },
      ],
      true,
    );
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "u-me" });
    seed(chat, { tallies: {}, totalVotes: 0 });
    const wrapper = mountPoll(chat, pollDoc(config));
    expect(
      wrapper.find('[data-testid="poll-option-a"]').attributes("role"),
    ).toBe("checkbox");
  });

  it("does NOT use v-html — a script-looking option label stays literal text", () => {
    const config = pollConfig([{ id: "x", label: "<script>x</script>" }]);
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "u-me" });
    seed(chat, { tallies: {}, totalVotes: 0 });
    const wrapper = mountPoll(chat, pollDoc(config));
    expect(wrapper.find("script").exists()).toBe(false);
    expect(wrapper.find(".chatom-poll__label").text()).toBe(
      "<script>x</script>",
    );
  });
});

describe("PollRenderer (chatom.poll) — voting", () => {
  it("dispatches act('vote', id) and optimistically bumps the tally", async () => {
    const config = pollConfig([
      { id: "pizza", label: "Pizza" },
      { id: "sushi", label: "Sushi" },
    ]);
    const start = { tallies: { pizza: 3, sushi: 1 }, totalVotes: 4 };
    // The REST response: the actor's projected state, incl. their own `voted`.
    const { fetch, calls } = makeFetch([
      {
        json: {
          data: {
            instanceId: INSTANCE,
            tallies: { pizza: 4, sushi: 1 },
            totalVotes: 5,
            voted: "pizza",
          },
        },
      },
    ]);
    const { chat } = makeChat(fetch, { userId: "u-me" });
    seed(chat, start);
    const wrapper = mountPoll(chat, pollDoc(config));

    await wrapper.find('[data-testid="poll-option-pizza"]').trigger("click");
    // Optimistic: pizza 3 → 4, total 4 → 5, visible before the POST settles.
    await nextTick();
    const pizzaCount = wrapper
      .find('[data-testid="poll-option-pizza"]')
      .find('[data-testid="poll-count"]')
      .text();
    expect(pizzaCount).toContain("4");
    expect(wrapper.find('[data-testid="poll-total"]').text()).toBe("5 votes");

    // The POST went to the action endpoint with the vote value.
    await flushAll();
    const post = calls.find((c) => c.method === "POST");
    expect(post).toBeDefined();
    expect(required(post).url).toContain(`/nodes/${INSTANCE}/actions`);
    expect(required(post).body.action_id).toBe("vote");
    expect(required(post).body.value).toBe("pizza");
  });

  it("highlights the actor's own `voted` after the REST response", async () => {
    const config = pollConfig([
      { id: "pizza", label: "Pizza" },
      { id: "sushi", label: "Sushi" },
    ]);
    const start = { tallies: { pizza: 0, sushi: 0 }, totalVotes: 0 };
    const { fetch } = makeFetch([
      {
        json: {
          data: {
            instanceId: INSTANCE,
            tallies: { pizza: 1, sushi: 0 },
            totalVotes: 1,
            voted: "pizza",
          },
        },
      },
    ]);
    const { chat } = makeChat(fetch, { userId: "u-me" });
    seed(chat, start);
    const wrapper = mountPoll(chat, pollDoc(config));

    const pizza = () => wrapper.find('[data-testid="poll-option-pizza"]');
    // Not voted yet.
    expect(pizza().attributes("aria-checked")).toBe("false");

    await pizza().trigger("click");
    await flushAll();
    await nextTick();

    // The actor's `voted` from the REST response highlights their choice.
    expect(pizza().attributes("aria-checked")).toBe("true");
    expect(wrapper.find(".chatom-poll__option--voted").exists()).toBe(true);
  });

  it("applies a FOREIGN extension.updated (other actor) to the tallies live", async () => {
    const config = pollConfig([
      { id: "pizza", label: "Pizza" },
      { id: "sushi", label: "Sushi" },
    ]);
    const start = { tallies: { pizza: 1, sushi: 1 }, totalVotes: 2 };
    const { chat, transport } = makeChat(makeFetch([]).fetch, {
      userId: "u-me",
    });
    seed(chat, start);
    // The channel must be subscribed for the transport echo to reach the store.
    chat.ensureChannelSubscription(CHANNEL);

    const wrapper = mountPoll(chat, pollDoc(config));

    // Let the watch request settle before sending the foreign broadcast. The
    // generic fake GET is intentionally not a recovery snapshot.
    await flushAll();
    chat.ensureChannelSubscription(CHANNEL);

    // A foreign actor votes sushi → the aggregate moves to sushi 2, total 3.
    transport.emit(channelName(CHANNEL), "extension.updated", eventEnvelope("extension.updated", {
      channel_position: 1,
      message_id: MESSAGE,
      channel_id: CHANNEL,
      instance_id: INSTANCE,
      type: "chatom.poll",
      version: 9,
      data: { tallies: { pizza: 1, sushi: 2 }, totalVotes: 3 },
      actor: { type: "user", id: "u-anna" },
      idempotency_key: "foreign-1",
    }));
    await nextTick();

    expect(wrapper.find('[data-testid="poll-total"]').text()).toBe("3 votes");
    const sushiCount = wrapper
      .find('[data-testid="poll-option-sushi"]')
      .find('[data-testid="poll-count"]')
      .text();
    expect(sushiCount).toContain("2");
  });

  it("multiselect allows multiple selections and toggles them off", async () => {
    const config = pollConfig(
      [
        { id: "a", label: "A" },
        { id: "b", label: "B" },
      ],
      true,
    );
    const start = { tallies: { a: 0, b: 0 }, totalVotes: 0 };
    // Three votes: select a, then b (both on), then toggle a off.
    const { fetch, calls } = makeFetch([
      {
        json: {
          data: {
            instanceId: INSTANCE,
            tallies: { a: 1, b: 0 },
            totalVotes: 1,
            voted: ["a"],
          },
        },
      },
      {
        json: {
          data: {
            instanceId: INSTANCE,
            tallies: { a: 1, b: 1 },
            totalVotes: 2,
            voted: ["a", "b"],
          },
        },
      },
      {
        json: {
          data: {
            instanceId: INSTANCE,
            tallies: { a: 0, b: 1 },
            totalVotes: 1,
            voted: ["b"],
          },
        },
      },
    ]);
    const { chat } = makeChat(fetch, { userId: "u-me" });
    seed(chat, start);
    const wrapper = mountPoll(chat, pollDoc(config));

    const a = () => wrapper.find('[data-testid="poll-option-a"]');
    const b = () => wrapper.find('[data-testid="poll-option-b"]');

    await a().trigger("click");
    await flushAll();
    await nextTick();
    expect(a().attributes("aria-checked")).toBe("true");

    await b().trigger("click");
    await flushAll();
    await nextTick();
    // BOTH selected — multiselect.
    expect(a().attributes("aria-checked")).toBe("true");
    expect(b().attributes("aria-checked")).toBe("true");
    // The second vote toggles only the clicked option. The server toggles each posted id.
    expect(required(calls.filter((c) => c.method === "POST")[1]).body.value).toEqual([
      "b",
    ]);

    // Toggle a OFF.
    await a().trigger("click");
    await flushAll();
    await nextTick();
    expect(a().attributes("aria-checked")).toBe("false");
    expect(b().attributes("aria-checked")).toBe("true");
    expect(required(calls.filter((c) => c.method === "POST")[2]).body.value).toEqual([
      "a",
    ]);
  });
});

describe("PollRenderer (chatom.poll) — graceful degradation", () => {
  it("never throws on a missing/empty data and renders an inert card", () => {
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "u-me" });
    chat.store.upsertMessage(
      serverMessage({ id: MESSAGE, channel_id: CHANNEL, nodes: [] }),
    );
    let wrapper!: ReturnType<typeof mount>;
    expect(() => {
      wrapper = mountPoll(chat, pollDoc({}));
    }).not.toThrow();
    // No options, no question → an empty but present poll group, never blank-crash.
    expect(wrapper.find(".chatom-poll").exists()).toBe(true);
    expect(wrapper.findAll(".chatom-poll__option")).toHaveLength(0);
    expect(wrapper.find('[data-testid="poll-total"]').text()).toBe("0 votes");
  });

  it("skips malformed option entries without throwing", () => {
    const config = {
      question: "Q",
      // A non-object, an object with no id, and a valid one — only the valid survives.
      options: [42, { label: "no id" }, { id: "ok", label: "OK" }],
      allowMultiselect: false,
    };
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "u-me" });
    seed(chat, { tallies: {}, totalVotes: 0 });
    let wrapper!: ReturnType<typeof mount>;
    expect(() => {
      wrapper = mountPoll(chat, pollDoc(config));
    }).not.toThrow();
    const options = wrapper.findAll(".chatom-poll__option");
    expect(options).toHaveLength(1);
    expect(wrapper.find('[data-testid="poll-option-ok"]').exists()).toBe(true);
  });

  it("does not send a vote when the aggregate is closed", async () => {
    const config = pollConfig([{ id: "pizza", label: "Pizza" }]);
    const recorded = makeFetch([]);
    const { chat } = makeChat(recorded.fetch, { userId: "u-me" });
    seed(chat, { tallies: { pizza: 1 }, totalVotes: 1, closed: true });
    const wrapper = mountPoll(chat, pollDoc(config));

    expect(wrapper.find('[data-testid="poll-closed"]').text()).toBe("Closed");
    const option = wrapper.find('[data-testid="poll-option-pizza"]');
    expect(option.attributes("disabled")).toBe("");
    await option.trigger("click");
    await flushAll();

    expect(recorded.calls.filter((call) => call.method === "POST")).toEqual([]);
  });

  it("tolerates a non-object tallies aggregate (treats it as empty)", () => {
    const config = pollConfig([{ id: "x", label: "X" }]);
    const { chat } = makeChat(makeFetch([]).fetch, { userId: "u-me" });
    seed(chat, { tallies: "broken" });
    let wrapper!: ReturnType<typeof mount>;
    expect(() => {
      wrapper = mountPoll(chat, pollDoc(config));
    }).not.toThrow();
    expect(
      wrapper
        .find('[data-testid="poll-option-x"]')
        .find('[data-testid="poll-count"]')
        .text(),
    ).toContain("0");
  });

  it("ignores unrelated typing/presence store updates without resetting local selection", async () => {
    const config = pollConfig([
      { id: "pizza", label: "Pizza" },
      { id: "sushi", label: "Sushi" },
    ]);
    const start = { tallies: { pizza: 0, sushi: 0 }, totalVotes: 0 };
    const { fetch } = makeFetch([
      {
        json: {
          data: {
            instanceId: INSTANCE,
            tallies: { pizza: 1, sushi: 0 },
            totalVotes: 1,
            voted: "pizza",
          },
        },
      },
    ]);
    const { chat } = makeChat(fetch, { userId: "u-me" });
    seed(chat, start);
    const wrapper = mountPoll(chat, pollDoc(config));

    const pizza = () => wrapper.find('[data-testid="poll-option-pizza"]');
    await pizza().trigger("click");
    await flushAll();
    await nextTick();
    expect(pizza().attributes("aria-checked")).toBe("true");

    // Unrelated store updates must not re-fire viewer_state projection and wipe votedIds.
    chat.store.setTyping(CHANNEL, "u-other");
    chat.store.setPresence(CHANNEL, ["u-other"]);
    await nextTick();
    expect(pizza().attributes("aria-checked")).toBe("true");
    wrapper.unmount();
  });
});

/** Flush microtasks + the macrotask the fake fetch resolves on. */
function flushAll(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, 0));
}

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
