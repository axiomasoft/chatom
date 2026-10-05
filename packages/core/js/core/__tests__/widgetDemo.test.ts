import { describe, expect, it } from "vitest";
import { createWidgetMock, ME } from "../../widget-demo/mock.js";
import { ChatomChat } from "../chat.js";
import { ChatomClient } from "../client.js";

function setup() {
  const mock = createWidgetMock();
  const client = new ChatomClient({ baseUrl: "https://demo.local/api/v1/chatom", fetch: mock.fetch });
  const chat = new ChatomChat({ client, transport: mock.transport, userId: ME });
  chat.connect();
  const channelId = mock.db.channelIds()[0];
  if (channelId === undefined) throw new Error("Missing demo channel");
  return { mock, client, chat, channelId };
}

describe("widget demo with the live SDK contract", () => {
  it("opens seeded history through recovery and applies incoming messages and reactions", async () => {
    const { mock, client, chat, channelId } = setup();
    try {
      const handle = await chat.channel(channelId).watch();
      const initial = chat.store.messages(channelId).length;
      expect(initial).toBe(3);
      expect(chat.store.messages(channelId).some((message) => message.reaction_summary?.["👍"] === 1)).toBe(true);
      mock.simulateIncoming(channelId);
      expect(chat.store.messages(channelId)).toHaveLength(initial + 1);
      const message = chat.store.messages(channelId)[0];
      if (message === undefined) throw new Error("Missing incoming demo message");
      expect(message.position).toBe(initial + 1);
      const reaction = await client.reactions.add(message.id, { emoji: "👍" });
      expect(reaction.reactor).toEqual({ type: "user", id: ME });
      expect(chat.store.messages(channelId)[0]?.reaction_summary).toEqual({ "👍": 1 });
      handle.unsubscribe();
    } finally {
      chat.disconnect();
    }
  });
});
