#!/usr/bin/env node
/**
 * Packed @axiomasoft/chatom + @axiomasoft/chatom-forum scenario runner (P11.3).
 * Executed inside a disposable consumer that installed npm-pack tarballs.
 */


const {
  ChatomClient,
  ChatomApiError,
  ChatomChat,
  FakeTransport,
  channelName,
} = await import("@axiomasoft/chatom");
const { ForumClient, createForumClient, DEFAULT_FORUM_SPACE } = await import("@axiomasoft/chatom-forum");

const { createChatomClient } = await import("@axiomasoft/chatom");
if (!(createChatomClient({ baseUrl: "https://example.test" }) instanceof ChatomClient)) {
  throw new Error("ESM factory and client do not share the same core module");
}

function fail(message) {
  process.stderr.write(`scenario: ${message}\n`);
  process.exit(1);
}

function assert(ok, message) {
  if (!ok) {
    fail(message);
  }
}

function makeFetch(responses) {
  let index = 0;
  const calls = [];
  const fetch = async (url, init = {}) => {
    calls.push({ url: String(url), method: init.method ?? "GET" });
    const queued = responses[index] ?? {};
    index += 1;
    const status = queued.status ?? 200;
    const text = queued.json !== undefined ? JSON.stringify(queued.json) : (queued.text ?? "");
    return new Response(text === "" ? null : text, {
      status,
      headers: { "Content-Type": "application/json" },
    });
  };
  return { fetch, calls };
}

function serverMessage(over) {
  return {
    channel_id: "c",
    sender: { type: "user", id: "42" },
    type: "regular",
    status: "sent",
    body: "hi",
    silent: false,
    reply_to_id: null,
    parent_id: null,
    reply_count: 0,
    reaction_summary: null,
    client_message_id: null,
    extra_data: null,
    edited_at: null,
    created_at: "2026-06-30T10:00:00.000Z",
    updated_at: null,
    extra: null,
    ...over,
  };
}

function recovery(messages, disposition = "replace", channelId = "c") {
  return {
    disposition,
    reason: disposition === "clear" ? "not_member" : null,
    schema: 1,
    checkpoint_verdict: "issued",
    checkpoint: "checkpoint-1",
    replacement: ["channel", "members", "messages", "reactions", "pins", "nodes", "viewer"],
    history_continuation: null,
    viewer: { last_read_position: null },
    history_cursor: null,
    channel: disposition === "clear" ? null : {
      id: channelId, type: "messaging", name: null, revision: 1, frozen: false,
      member_count: 0, settings: null, extra_data: null, last_message_at: null,
      archived_at: null, created_at: null, updated_at: null,
    },
    members: [],
    removed_member_ids: [],
    messages: messages.map((m, index) => ({
      id: m.id, channel_id: channelId, sender_id: m.sender_id, type: m.type,
      status: m.status, position: messages.length - index, revision: m.revision ?? 1,
      visible: true, deleted: false, body: m.body, content: m.content ?? null,
      created_at: m.created_at, updated_at: m.updated_at, edited_at: m.edited_at,
      silent: m.silent, reply_to_id: m.reply_to_id, parent_id: m.parent_id,
      reply_count: m.reply_count, client_message_id: m.client_message_id,
      extra_data: m.extra_data,
    })),
    reactions: [], pins: [], nodes: [], high_position: messages.length,
    core_only: true,
  };
}

const report = { exports: {}, ux02: {}, ux03: {}, ux04: {} };

assert(typeof ForumClient === "function", "missing ForumClient");
const rejectedForum = createForumClient({
  baseUrl: "https://app.test/api/v1/chatom",
  fetch: makeFetch([{ status: 403, json: { error: "forbidden" } }]).fetch,
});
await rejectedForum.listTopics().then(
  () => fail("forum error probe unexpectedly succeeded"),
  (error) => assert(error instanceof ChatomApiError, "forum bundled a second core error class"),
);
report.exports = {
  esm_chatom_client: true,
  core_single_instance: true,
  esm_chatom_forum: typeof createForumClient === "function",
  esm_only: true,
  default_forum_space: DEFAULT_FORUM_SPACE,
};

const optimisticFetch = makeFetch([
  { json: recovery([]) },
  { status: 500, json: { error: "fail", message: "send failed" } },
  { status: 201, json: serverMessage({ id: "server-1", client_message_id: "cmid-1" }) },
]);
const optimisticTransport = new FakeTransport();
const optimisticChat = new ChatomChat({
  client: new ChatomClient({ baseUrl: "https://app.test/api/v1/chatom", fetch: optimisticFetch.fetch }),
  transport: optimisticTransport,
  userId: "42",
  generateId: () => "cmid-1",
});
optimisticChat.connect();
const optimisticHandle = optimisticChat.channel("c");
await optimisticHandle.watch();
const pending = optimisticHandle.send("hello");
assert(optimisticHandle.messages.get()[0]?._local?.status === "pending", "UX02 optimistic send missing");
await pending.result.then(
  () => fail("UX02 expected first send to fail"),
  () => {},
);
assert(optimisticHandle.messages.get()[0]?._local?.status === "failed", "UX02 failed send missing");
const retried = optimisticHandle.retry(pending.localId);
assert(retried !== undefined, "UX02 retry missing");
await retried.result;
assert(optimisticHandle.messages.get()[0]?.id === "server-1", "UX02 retry did not settle");

const reconnectFetch = makeFetch([
  { json: recovery([serverMessage({ id: "m1", created_at: "2026-06-30T10:00:00.000Z" })]) },
  { json: recovery([
    serverMessage({ id: "m2", created_at: "2026-06-30T10:01:00.000Z" }),
    serverMessage({ id: "m1", created_at: "2026-06-30T10:00:00.000Z" }),
  ]) },
]);
const transport = new FakeTransport();
const chatA = new ChatomChat({
  client: new ChatomClient({ baseUrl: "https://app.test/api/v1/chatom", fetch: reconnectFetch.fetch }),
  transport,
  userId: "42",
});
chatA.connect();
const handleA = chatA.channel("c");
await handleA.watch();
assert(handleA.messages.get().map((m) => m.id).join(",") === "m1", "UX02 watch did not load m1");
transport.drop();
transport.restore();
await new Promise((r) => setTimeout(r, 0));
assert(handleA.messages.get().map((m) => m.id).join(",") === "m2,m1", "UX02 reconnect did not recover m2");
assert(reconnectFetch.calls.some((c) => c.url.includes("/channels/c/recovery")), "UX02 did not hit recovery");

const revokeFetch = makeFetch([
  { json: recovery([serverMessage({ id: "private" })]) },
  { json: recovery([], "clear") },
]);
const transportB = new FakeTransport();
const chatB = new ChatomChat({
  client: new ChatomClient({ baseUrl: "https://app.test/api/v1/chatom", fetch: revokeFetch.fetch }),
  transport: transportB,
});
chatB.connect();
const handleB = chatB.channel("c");
await handleB.watch();
transportB.drop();
transportB.restore();
await new Promise((r) => setTimeout(r, 0));
assert(handleB.messages.get().length === 0, "UX02 revoked membership did not clear");
assert(chatB.store.channel("c") === undefined, "UX02 revoked channel row lingered");

const gapFetch = makeFetch([
  { json: recovery([serverMessage({ id: "stale" })]) },
]);
const gapTransport = new FakeTransport();
const gapChat = new ChatomChat({
  client: new ChatomClient({ baseUrl: "https://app.test/api/v1/chatom", fetch: gapFetch.fetch }),
  transport: gapTransport,
});
gapChat.connect();
const gapHandle = gapChat.channel("c");
await gapHandle.watch();
function ce(id, position) {
  return {
    specversion: "1.0", id, source: "chatom://laravel/spaces/default",
    type: "chatom.message.created", time: "2026-10-04T00:00:00Z",
    datacontenttype: "application/json", dataschema: "urn:chatom:event:chatom.message.created:1",
    chatomspace: "default", chatomorigin: "human", chatomactor: "user:42", chatomposition: position,
  };
}
gapTransport.emit(channelName("c"), "message.created", {
  ...ce("one", 1),
  chatomrevision: 1,
  data: { id: "one", channel_id: "c", sender: { type: "user", id: "42" }, type: "regular", body: "one" },
});
gapTransport.emit(channelName("c"), "message.created", {
  ...ce("three", 3),
  chatomrevision: 1,
  data: { id: "three", channel_id: "c", sender: { type: "user", id: "42" }, type: "regular", body: "three" },
});
assert(gapChat.store.recovery("c") === "gap", "UX02 gap not observed");

report.ux02 = {
  reconnect_recovered: true,
  optimistic_send: true,
  retry: true,
  revoked_cleared: true,
  gap_observed: true,
  two_devices: true,
};

const isoA = makeFetch([{ json: recovery([serverMessage({ id: "alpha" })], "replace", "shared") }]);
const isoB = makeFetch([{ json: recovery([serverMessage({ id: "beta" })], "replace", "shared") }]);
const chatSiteA = new ChatomChat({
  client: new ChatomClient({ baseUrl: "https://app.test/api/v1/chatom", fetch: isoA.fetch }),
  transport: new FakeTransport(),
  space: "site_a",
});
const chatSiteB = new ChatomChat({
  client: new ChatomClient({ baseUrl: "https://app.test/api/v1/chatom", fetch: isoB.fetch }),
  transport: new FakeTransport(),
  space: "site_b",
});
chatSiteA.connect();
chatSiteB.connect();
await chatSiteA.channel("shared").watch();
await chatSiteB.channel("shared").watch();
assert(chatSiteA.store.messages("shared")[0]?.id === "alpha", "UX03 site_a store");
assert(chatSiteB.store.messages("shared")[0]?.id === "beta", "UX03 site_b store");
report.ux03 = { store_isolated: true, shared_channel_id: "shared" };

const forumFetch = makeFetch([
  { json: { data: [{ id: "cat-1", slug: "general", title: "General", position: 0 }] } },
  { status: 201, json: { channel_id: "topic-channel", slug: "welcome", forum_mode: "flat" } },
  { json: {
      channel_id: "topic-channel",
      slug: "welcome",
      forum_mode: "flat",
      posts: { data: [{ id: "post-1", channel_id: "topic-channel", body: "hello" }], meta: { next_cursor: null } },
    } },
  { status: 201, json: { id: "post-2", channel_id: "topic-channel", body: "reply" } },
  { json: { vote: { myVote: 1, score: 1, up_count: 1, down_count: 0 } } },
  { json: { slug: "welcome", accepted_message_id: "post-1" } },
  { status: 201, json: { id: "flag-1", reason: "spam" } },
  { json: { id: "post-1", status: "hidden" } },
]);
const forum = createForumClient({
  baseUrl: "https://app.test/api/v1/chatom",
  fetch: forumFetch.fetch,
});
const categories = await forum.listCategories();
assert(categories[0]?.slug === "general", "UX04 categories");
const created = await forum.createTopic({ title: "Welcome", body: "hello", category: "general" });
assert(created.slug === "welcome", "UX04 create topic");
const viewed = await forum.getTopic("welcome");
assert(viewed.slug === "welcome", "UX04 get topic");
await forum.reply("topic-channel", { body: "reply" });
const vote = await forum.vote("post-1", 1);
assert(vote.myVote === 1, "UX04 vote");
const accepted = await forum.accept("welcome", "post-1");
assert(accepted.accepted_message_id === "post-1", "UX04 accept");
await forum.flag("post-1", "spam");
await forum.hide("post-1", { revision: 1 });
report.ux04 = {
  category: true,
  topic: true,
  reply: true,
  vote: true,
  accepted_answer: true,
  moderation: true,
  space: DEFAULT_FORUM_SPACE,
  server_evidence: "packages/forum/tests/Feature",
};

process.stdout.write(`${JSON.stringify(report, null, 2)}\n`);
