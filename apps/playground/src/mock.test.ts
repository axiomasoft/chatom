import { afterEach, describe, expect, it } from "vitest";
import type { ChatomChat } from "@axiomasoft/chatom";
import { createMockChat, ME } from "./mock.js";
import { createMockForum, FORUM_POLL_INSTANCE } from "./forumMock.js";

const chats: ChatomChat[] = [];

afterEach(() => {
  for (const chat of chats.splice(0)) chat.disconnect();
});

describe("playground mock through the public chat flow", () => {
  it("recovers a direct channel and receives its actual peer over realtime", async () => {
    const mock = createMockChat();
    chats.push(mock.chat);
    const row = mock.db.channels.find((row) => row.channel.type === "direct");
    if (!row) throw new Error("Missing seeded direct channel");
    const channel = mock.chat.channel(row.channel.id);
    await channel.watch();
    const before = mock.chat.store.messages(channel.id).length;

    mock.simulateIncoming(channel.id);

    const messages = mock.chat.store.messages(channel.id);
    const incoming = row.messages.at(-1)!;
    expect(messages).toHaveLength(before + 1);
    expect(messages.find((message) => message.id === incoming.id)).toMatchObject({
      sender: { type: "user", id: "u-ben" },
      chatomorigin: "human",
      chatomactor: "user:u-ben",
    });
    expect(channel.members().some((member) => member.member.id === "u-ben")).toBe(true);
    await channel.loadFirstPage();
    expect(mock.chat.store.messages(channel.id).find((message) => message.id === incoming.id)?.sender_kind).toBe("human");
  });

  it("applies reaction, edit and tombstone broadcasts to a watched channel", async () => {
    const mock = createMockChat();
    chats.push(mock.chat);
    const row = mock.db.channels[0]!;
    const channel = mock.chat.channel(row.channel.id);
    await channel.watch();
    const message = row.messages.find((message) => message.sender.id === ME)!;
    const current = () => mock.chat.store.messages(channel.id).find((row) => row.id === message.id);

    const reaction = await mock.chat.client.reactions.add(message.id, { emoji: "🧪" });
    expect(reaction.reactor).toEqual({ type: "user", id: ME });
    expect(current()?.reaction_summary?.["🧪"]).toBe(1);
    await channel.unreact(message.id, "🧪");
    expect(current()?.reaction_summary?.["🧪"]).toBeUndefined();
    await channel.edit(message.id, "Edited through the mock");
    expect(current()?.body).toBe("Edited through the mock");
    await channel.deleteMessage(message.id);
    expect(current()).toMatchObject({ type: "deleted", body: null });
  });

  it("reconciles own poll actions and receives another actor's aggregate", async () => {
    const mock = createMockChat();
    chats.push(mock.chat);
    const target = mock.pollTarget("demo-poll-single-1");
    if (!target) throw new Error("Missing seeded poll");
    const channel = mock.chat.channel(target.channelId);
    await channel.watch();
    // Core recovery omits feature projections; history supplies resolved nodes.
    await channel.loadFirstPage();
    const node = () => mock.chat.store.messages(channel.id)
      .find((message) => message.id === target.messageId)?.nodes
      .find((node) => node.instanceId === target.instanceId);
    const result = await channel.extensionAction(target.messageId, target.instanceId, {
      actionId: "vote",
      value: "pizza",
      idempotencyKey: "mock-own-vote",
    }).result;
    expect(node()?.data).toEqual(result);
    expect(node()?.data.voted).toEqual(["pizza"]);
    const ownTallies = result.tallies as Record<string, number>;
    const before = node()?.version ?? 0;

    mock.voteOtherActor(target.instanceId, "sushi");

    expect(node()?.version).toBeGreaterThan(before);
    expect((node()?.data.tallies as Record<string, number>).sushi).toBe((ownTallies.sushi ?? 0) + 1);
    expect(node()?.data.totalVotes).toBe((result.totalVotes as number) + 1);
  });

  it("accepts the forum poll's actor-tagged broadcast through its chat transport", async () => {
    const mock = createMockForum();
    chats.push(mock.chat);
    const target = mock.pollTarget();
    if (!target) throw new Error("Missing seeded forum poll");
    const channel = mock.chat.channel(target.channelId);
    await channel.watch();
    await channel.loadFirstPage();
    // A client action without an optimistic action handle must apply its broadcast.
    await mock.chat.client.nodes.action(target.messageId, FORUM_POLL_INSTANCE, {
      actionId: "vote",
      value: "css-vars",
      idempotencyKey: "forum-direct-vote",
    });
    const node = mock.chat.store.messages(channel.id)
      .find((message) => message.id === target.messageId)?.nodes
      .find((node) => node.instanceId === FORUM_POLL_INSTANCE);
    expect(node?.data).toEqual({ tallies: { "css-vars": 6, sass: 1, json: 2 }, totalVotes: 9 });
  });
});
