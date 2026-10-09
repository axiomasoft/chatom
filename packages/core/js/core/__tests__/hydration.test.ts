import { describe, expect, it, vi } from "vitest";

import { ChatomClient } from "../client.js";
import { ChatomChat } from "../chat.js";
import { MessageHydrator } from "../hydration.js";
import { ChatomStore } from "../store.js";
import { FakeTransport, channelName } from "../transport.js";
import type { Message, MessageDocument } from "../types.js";
import { eventEnvelope } from "./eventEnvelope.js";
import { makeFetch, type QueuedResponse } from "./helpers.js";

const BASE = "https://app.test/api/v1/chatom";
const SENDER = { type: "user", id: "99" };
const doc = (text: string): MessageDocument => ({
  schemaVersion: 1,
  type: "doc",
  content: [{ type: "paragraph", content: [{ type: "text", text }] }],
});

function serverMessage(over: Partial<Message> & Pick<Message, "id">): Message {
  return {
    content: doc("full"), nodes: [], position: 1, revision: 1, viewer_state: null,
    channel_id: "c", sender: SENDER, type: "regular", status: "sent", body: "full",
    silent: false, reply_to_id: null, parent_id: null, reaction_summary: null,
    client_message_id: null, extra_data: null, edited_at: null,
    created_at: "2026-06-30T10:00:00.000Z", updated_at: "2026-06-30T10:00:00.000Z", extra: null,
    ...over,
  };
}

function created(data: Record<string, unknown>, revision?: number) {
  return eventEnvelope("message.created", {
    id: JSON.stringify(["created", data.id, revision, Math.random()]),
    data: { channel_id: "c", sender: SENDER, type: "regular", ...data },
    ...(revision === undefined ? {} : { chatomrevision: revision }),
  });
}

function updated(data: Record<string, unknown>, revision?: number) {
  return eventEnvelope("message.updated", {
    id: JSON.stringify(["updated", data.id, revision, Math.random()]),
    data: { channel_id: "c", type: "regular", ...data },
    ...(revision === undefined ? {} : { chatomrevision: revision }),
  });
}

function setup(responses: QueuedResponse[]) {
  const fake = makeFetch(responses);
  const client = new ChatomClient({ baseUrl: BASE, fetch: fake.fetch });
  const transport = new FakeTransport();
  const chat = new ChatomChat({ client, transport, userId: "42" });
  chat.connect();
  chat.ensureChannelSubscription("c");
  const emit = (event: string, envelope: unknown) => { transport.emit(channelName("c"), event, envelope); };

  return { fake, chat, emit, store: chat.store };
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

describe("realtime content + partial", () => {
  it("renders content straight from the event without any GET", async () => {
    const { fake, emit, store } = setup([]);

    emit("message.created", created({ id: "m1", body: "hi", content: doc("hi") }, 1));
    await flush();

    expect(store.messages("c")[0]?.content).toEqual(doc("hi"));
    expect(fake.calls).toHaveLength(0);
  });

  it("hydrates a partial event with one GET and applies the full message", async () => {
    const { fake, emit, store } = setup([{ json: { data: serverMessage({ id: "m1", revision: 1 }) } }]);

    emit("message.created", created({ id: "m1", partial: true }, 1));
    await flush();

    expect(fake.calls.map((call) => `${call.method} ${call.url}`)).toEqual([`GET ${BASE}/messages/m1`]);
    expect(store.messages("c")[0]?.content).toEqual(doc("full"));
    expect(store.messages("c")[0]?.body).toBe("full");
  });

  it("hydrates an event that carries no document", async () => {
    const { fake, emit, store } = setup([{ json: { data: serverMessage({ id: "m1" }) } }]);

    emit("message.created", created({ id: "m1", body: "plain" }, 1));
    await flush();

    expect(fake.calls).toHaveLength(1);
    expect(store.messages("c")[0]?.content).toEqual(doc("full"));
  });

  it("hydrates extension documents to obtain omitted companion resources", async () => {
    const content: MessageDocument = { schemaVersion: 1, type: "doc", content: [{
      type: "extension", attrs: {
        ext: "chatom.voice-message", instanceId: "clip", version: 1,
        status: "ok", reason: null, data: { attachmentIndex: 0 }, fallbackText: "audio preview",
      },
    }] };
    const attachments = [{ type: "voice", url: "https://cdn.test/clip", size_bytes: 100, name: "clip", meta: {} }];
    const { fake, emit, store } = setup([{ json: { data: serverMessage({ id: "m1", content, attachments }) } }]);

    emit("message.created", created({ id: "m1", content }, 1));
    await flush();

    expect(fake.calls).toHaveLength(1);
    expect(store.messages("c")[0]?.attachments).toEqual(attachments);
  });

  it("coalesces several events of one message into one in-flight GET", async () => {
    const { fake, emit, store } = setup([
      { json: { data: serverMessage({ id: "m1", revision: 3, body: "third", content: doc("third") }) } },
    ]);

    emit("message.created", created({ id: "m1", partial: true }, 1));
    emit("message.updated", updated({ id: "m1", partial: true }, 2));
    emit("message.updated", updated({ id: "m1", partial: true }, 3));
    await flush();

    expect(fake.calls).toHaveLength(1);
    expect(store.messages("c")[0]?.content).toEqual(doc("third"));
    expect(store.messages("c")[0]?.revision).toBe(3);
  });

  it("re-reads when the answer is older than the revision a later event announced", async () => {
    const { fake, emit, store } = setup([
      { json: { data: serverMessage({ id: "m1", revision: 1, content: doc("old") }) } },
      { json: { data: serverMessage({ id: "m1", revision: 2, content: doc("new") }) } },
    ]);

    emit("message.created", created({ id: "m1", partial: true }, 1));
    emit("message.updated", updated({ id: "m1", partial: true }, 2));
    await flush();
    await flush();

    expect(fake.calls).toHaveLength(2);
    expect(store.messages("c")[0]?.content).toEqual(doc("new"));
  });

  it("discards an answer with a revision below the stored one", async () => {
    const { emit, store } = setup([
      { json: { data: serverMessage({ id: "m1", revision: 1, content: doc("stale") }) } },
      { json: { data: serverMessage({ id: "m1", revision: 2, content: doc("fresh") }) } },
      { json: { data: serverMessage({ id: "m1", revision: 2, content: doc("fresh") }) } },
    ]);

    emit("message.created", created({ id: "m1", content: doc("v2") }, 2));
    emit("message.updated", updated({ id: "m1", partial: true }, 2));
    await flush();
    await flush();

    expect(store.messages("c")[0]?.content).not.toEqual(doc("stale"));
  });

  it("does not resurrect a message deleted while the GET was in flight", async () => {
    const { emit, store } = setup([{ json: { data: serverMessage({ id: "m1", revision: 1 }) } }]);

    emit("message.created", created({ id: "m1", partial: true }, 1));
    emit("message.deleted", eventEnvelope("message.deleted", {
      id: JSON.stringify(["deleted", "m1"]), data: { id: "m1", channel_id: "c", scope: "everyone" }, chatomrevision: 2,
    }));
    await flush();

    expect(store.messages("c")).toEqual([]);
  });

  it("treats a 404 as nothing to complete and asks for no recovery", async () => {
    const { emit, store } = setup([{ status: 404, json: { type: "about:blank", title: "Not Found", status: 404, code: "message_not_found" } }]);

    emit("message.created", created({ id: "m1", partial: true }, 1));
    await flush();

    expect(store.recovery("c")).toBe("current");
    expect(store.messages("c")).toEqual([]);
  });

  it("falls back to recovery when the read fails", async () => {
    const { emit, store } = setup([{ status: 500, json: { type: "about:blank", title: "Boom", status: 500, code: "internal" } }]);

    emit("message.created", created({ id: "m1", partial: true }, 1));
    await flush();

    expect(store.recovery("c")).toBe("gap");
  });

  it("stores the document of a message.updated and keeps it when only body changes elsewhere", async () => {
    const { fake, emit, store } = setup([]);

    emit("message.created", created({ id: "m1", body: "a", content: doc("a") }, 1));
    emit("message.updated", updated({ id: "m1", body: "b", content: doc("b") }, 2));
    await flush();

    expect(store.messages("c")[0]?.content).toEqual(doc("b"));
    expect(fake.calls).toHaveLength(0);
  });
});

describe("MessageHydrator", () => {
  it("does not restore a channel cleared while a message read was in flight", async () => {
    const store = new ChatomStore();
    const client = new ChatomClient({ baseUrl: BASE, fetch: makeFetch([]).fetch });
    const message = serverMessage({ id: "m1" });
    store.upsertMessages("c", [message]);
    let resolveRead!: (message: Message) => void;
    vi.spyOn(client.messages, "get").mockImplementation(() => new Promise((resolve) => { resolveRead = resolve; }));
    const hydrator = new MessageHydrator(client, store);

    const pending = hydrator.hydrate("c", "m1", 1);
    store.removeChannel("c");
    resolveRead(message);
    await pending;

    expect(store.messages("c")).toEqual([]);
  });

  it("re-reads a projection changed by a reaction while the GET was in flight", async () => {
    const store = new ChatomStore();
    const client = new ChatomClient({ baseUrl: BASE, fetch: makeFetch([]).fetch });
    const message = serverMessage({ id: "m1" });
    store.upsertMessages("c", [message]);
    let resolveRead!: (message: Message) => void;
    const get = vi.spyOn(client.messages, "get")
      .mockImplementationOnce(() => new Promise((resolve) => { resolveRead = resolve; }))
      .mockResolvedValueOnce({ ...message, reaction_summary: { "👍": 1 } });
    const hydrator = new MessageHydrator(client, store);

    const pending = hydrator.hydrate("c", "m1", 1);
    store.applyReactionAdded("c", "m1", "👍");
    resolveRead(message);
    await pending;

    expect(store.messages("c")[0]?.reaction_summary).toEqual({ "👍": 1 });
    expect(get).toHaveBeenCalledTimes(2);
  });

  it("re-reads node state changed by an extension event while the GET was in flight", async () => {
    const store = new ChatomStore();
    const client = new ChatomClient({ baseUrl: BASE, fetch: makeFetch([]).fetch });
    const node = { type: "example.vote", version: 1, instanceId: "vote", status: "ok" as const, reason: null, fallbackText: null, data: { count: 0 } };
    const message = serverMessage({ id: "m1", nodes: [node] });
    store.upsertMessages("c", [message]);
    let resolveRead!: (message: Message) => void;
    const get = vi.spyOn(client.messages, "get")
      .mockImplementationOnce(() => new Promise((resolve) => { resolveRead = resolve; }))
      .mockResolvedValueOnce({ ...message, nodes: [{ ...node, data: { count: 1 } }] });
    const hydrator = new MessageHydrator(client, store);

    const pending = hydrator.hydrate("c", "m1", 1);
    store.applyExtensionUpdated({ channelId: "c", messageId: "m1", instanceId: "vote", version: 1, data: { count: 1 } });
    resolveRead(message);
    await pending;

    expect(store.messages("c")[0]?.nodes[0]?.data).toEqual({ count: 1 });
    expect(get).toHaveBeenCalledTimes(2);
  });

  it("ignores an in-flight response after disconnect", async () => {
    const { chat, emit, store } = setup([{ json: { data: serverMessage({ id: "m1" }) } }]);

    emit("message.created", created({ id: "m1", partial: true }, 1));
    chat.disconnect();
    await flush();

    expect(store.messages("c")[0]?.content).toBeNull();
  });

  it("stops attaching after teardown", () => {
    const store = new ChatomStore();
    const client = new ChatomClient({ baseUrl: BASE, fetch: makeFetch([]).fetch });
    const hydrator = new MessageHydrator(client, store);
    const request = vi.spyOn(hydrator, "hydrate").mockResolvedValue();

    const detach = hydrator.attach();
    store.requestMessageHydration("c", "m1", 1);
    detach();
    store.requestMessageHydration("c", "m2", 1);

    expect(request).toHaveBeenCalledTimes(1);
  });
});
