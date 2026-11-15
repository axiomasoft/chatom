import { eventEnvelope } from "../../core/__tests__/eventEnvelope.js";
/**
 * Vue tests — `useExtensionAction`: the reactive action dispatcher.
 *
 * Drives a real `ChatomChat` on the injectable-fetch + FakeTransport harness, so
 * the composable exercises the real optimistic→POST→reconcile→dedup machinery in
 * `@axiomasoft/chatom`. Pairs with `useExtensionState` for reading state.
 */
import { describe, expect, it } from "vitest";
import { defineComponent, h, type Component } from "vue";
import { mount } from "@vue/test-utils";
import {
  channelName,
  type ChatomChat,
  type MessageExtension,
} from "@axiomasoft/chatom";
import { makeChat, makeFetch, serverMessage } from "./helpers.js";
import ChatProvider from "../components/ChatProvider.vue";
import { useExtensionAction } from "../composables/useExtensionAction.js";

function counterExtension(count: number): MessageExtension {
  return {
    status: "ok",
    reason: null,

    type: "test.counter",
    version: 1,
    instanceId: "ext-1",
    fallbackText: "🔢",
    data: { count },
  };
}

/** Seed the chat's store with one message carrying a counter extension. */
function seedCounter(chat: ChatomChat, count = 0): void {
  chat.store.upsertMessage(
    serverMessage({
      id: "m-1",
      channel_id: "c",
      nodes: [counterExtension(count)],
    }),
  );
}

function extData(chat: ChatomChat): Record<string, unknown> | undefined {
  return chat.store
    .messages("c")
    .find((m) => m.id === "m-1")
    ?.nodes.find((e) => e.instanceId === "ext-1")?.data;
}

function mountUnderChat(chat: ChatomChat, child: Component) {
  return mount(
    defineComponent({
      setup() {
        return () =>
          h(ChatProvider, { chat } as never, { default: () => h(child) });
      },
    }),
  );
}

describe("useExtensionAction", () => {
  it("applies optimistically then reconciles from the projected state", async () => {
    const { fetch } = makeFetch([{ json: { data: { count: 10 } } }]);
    const { chat } = makeChat(fetch, { userId: "u-me" });
    seedCounter(chat, 3);

    let api!: ReturnType<typeof useExtensionAction>;
    const Child = defineComponent({
      setup() {
        api = useExtensionAction("c", "m-1", "ext-1");
        return () => h("div");
      },
    });
    mountUnderChat(chat, Child);

    const promise = api.act("increment", 1, (cur) => ({
      count: ((cur.count as number)) + 1,
    }));
    // Optimistic value visible synchronously (3 → 4).
    expect(extData(chat)).toEqual({ count: 4 });
    expect(api.pending.value).toBe(true);

    const data = await promise;
    expect(data).toEqual({ count: 10 });
    expect(extData(chat)).toEqual({ count: 10 });
    expect(api.pending.value).toBe(false);
    expect(api.error.value).toBeNull();
  });

  it("does NOT double-apply the actor's OWN echo but DOES apply another actor's", async () => {
    // The server commits the action and reports the event id it broadcasts, so the
    // own echo is classified exactly (a reply without the required event_id is malformed and forces recovery).
    const { fetch } = makeFetch([{ json: { data: { count: 4 }, event_id: "extension.updated:mine" } }]);
    const { chat, transport } = makeChat(fetch, { userId: "u-me" });
    seedCounter(chat, 3);
    // The channel must be subscribed for the transport echo to reach the store.
    chat.ensureChannelSubscription("c");

    let api!: ReturnType<typeof useExtensionAction>;
    const Child = defineComponent({
      setup() {
        api = useExtensionAction("c", "m-1", "ext-1");
        return () => h("div");
      },
    });
    mountUnderChat(chat, Child);

    // Drive the action with a known idempotency key so we can echo it back.
    const dispatch = chat.channel("c").extensionAction("m-1", "ext-1", {
      actionId: "increment",
      value: 1,
      optimistic: (cur) => ({ count: ((cur.count as number)) + 1 }),
      idempotencyKey: "idmp-mine",
      generateId: () => "idmp-mine",
    });
    await dispatch.result;
    expect(extData(chat)).toEqual({ count: 4 });

    // The actor's OWN echo (same key) — must be deduped, not re-applied.
    transport.emit(channelName("c"), "extension.updated", eventEnvelope("extension.updated", {
      id: "extension.updated:mine",
      data: {
        message_id: "m-1",
        channel_id: "c",
        instance_id: "ext-1",
        type: "test.counter",
        version: 9,
        data: { count: 999 },
        actor: { type: "user", id: "u-me" },
        idempotency_key: "idmp-mine",
      },
    }));
    expect(extData(chat)).toEqual({ count: 4 });

    // ANOTHER actor's echo (different key) — applied, aggregate moves to 5.
    transport.emit(channelName("c"), "extension.updated", eventEnvelope("extension.updated", {
      message_id: "m-1",
      channel_id: "c",
      instance_id: "ext-1",
      type: "test.counter",
      version: 10,
      data: { count: 5 },
      actor: { type: "user", id: "u-anna" },
      idempotency_key: "idmp-anna",
    }));
    expect(extData(chat)).toEqual({ count: 5 });

    // Keep `api` referenced so the composable wiring is part of the test surface.
    expect(api.pending.value).toBe(false);
  });

  it("reverts the optimistic state and surfaces the error on a failed action", async () => {
    const { fetch } = makeFetch([
      {
        status: 403,
        json: {
          type: "urn:chatom:problem:action_not_allowed",
          code: "action_not_allowed",
          title: "Failure",
          status: 400,
          detail: "nope",
          instance: "/chatom",
        },
      },
    ]);
    const { chat } = makeChat(fetch, { userId: "u-me" });
    seedCounter(chat, 3);

    let api!: ReturnType<typeof useExtensionAction>;
    const Child = defineComponent({
      setup() {
        api = useExtensionAction("c", "m-1", "ext-1");
        return () => h("div");
      },
    });
    mountUnderChat(chat, Child);

    const promise = api.act("increment", 1, (cur) => ({
      count: ((cur.count as number)) + 1,
    }));
    expect(extData(chat)).toEqual({ count: 4 });

    await expect(promise).rejects.toThrow();
    // Reverted to the pre-action state.
    expect(extData(chat)).toEqual({ count: 3 });
    expect(api.error.value).toBeTruthy();
    expect(api.pending.value).toBe(false);
  });
});
