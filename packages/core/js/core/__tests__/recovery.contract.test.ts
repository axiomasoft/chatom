import { describe, expect, it, vi } from "vitest";
import { ChatomClient } from "../client.js";
import { ChatomChat } from "../chat.js";
import { ChatomStore } from "../store.js";
import { FakeTransport, channelName } from "../transport.js";
import { MessageSentEnvelope, MinimalMessage } from "../../generated/fixtures.js";
import type { RecoverySnapshot } from "../types.js";
import { applyEvent } from "../realtime.js";

const channel = MessageSentEnvelope.data.channel_id;
function notice(position: number, id = `event-${String(position)}`) {
  return {
    ...MessageSentEnvelope,
    id,
    chatomposition: position,
    chatomrevision: position,
    data: {
      ...MessageSentEnvelope.data,
      id: `message-${String(position)}`,
      content: { schemaVersion: 1, type: "doc", content: [] },
    },
  };
}
function snapshot(position: number): RecoverySnapshot {
  return {
    schema: 1, core_only: true, disposition: "replace", reason: null,
    checkpoint: "checkpoint", checkpoint_verdict: "issued", high_position: position,
    channel: { id: channel, type: "messaging", name: null, title: null, locked_at: null,
      revision: 1, frozen: false, member_count: 0, settings: null, extra_data: null,
      last_message_at: null, archived_at: null, created_at: "2026-10-04T00:00:00Z", updated_at: "2026-10-04T00:00:00Z" },
    members: [], removed_members: [], messages: [], reactions: [], pins: [],
    nodes: [], viewer: { last_read_position: null }, history_cursor: null, history_continuation: null,
    replacement: ["channel", "members", "messages", "reactions", "pins", "nodes", "viewer"],
  };
}
function setup() {
  const transport = new FakeTransport();
  const client = new ChatomClient({ baseUrl: "https://chatom.test" });
  const recover = vi.spyOn(client.channels, "recover").mockResolvedValue(snapshot(0));
  const chat = new ChatomChat({ client, transport });
  chat.connect();
  chat.ensureChannelSubscription(channel);
  const emit = (payload: unknown) => { transport.emit(channelName(channel), "ignored-transport-label", payload); };
  return { chat, transport, recover, emit };
}

describe("CE recovery contract using the PHP event fixture", () => {
  it("retains resolved nodes, attachment ordinals, viewer ownership and counts from recovery", () => {
    const store = new ChatomStore();
    const replacement = snapshot(17);
    const nodes = [{ instanceId: "poll-1", type: "chatom.poll", version: 1, data: { totalVotes: 3 }, status: "ok" as const, reason: null, fallbackText: "[Poll]" }];
    const attachments = [{ type: "audio" as const, url: "https://cdn.test/voice-message.ogg", size_bytes: 12, name: "voice-message.ogg", meta: null, index: 1 }];
    const viewer = { own_reactions: ["👍"], poll: { "poll-1": { voted: ["a"] } } };
    replacement.messages = [{ ...MinimalMessage, channel_id: channel, position: 17, revision: 4, visible: true, deleted: false, nodes, attachments, viewer_state: viewer, reaction_summary: { "👍": 2 } }];
    store.replaceRecoverySnapshot(channel, replacement);
    expect(store.messages(channel)[0]).toMatchObject({ nodes, attachments, viewer_state: viewer, reaction_summary: { "👍": 2 } });
  });
  it("retains message positions from an authoritative replacement", () => {
    const store = new ChatomStore();
    const replacement = snapshot(17);
    replacement.messages = [{ ...MinimalMessage, channel_id: channel, position: 17, revision: 4, visible: true, deleted: false }];
    store.replaceRecoverySnapshot(channel, replacement);
    expect(store.messages(channel)[0]).toMatchObject({ position: 17, revision: 4 });
  });
  it("keeps a creation notice's revision so a stale edit cannot roll it back", () => {
    const store = new ChatomStore();
    const created = { ...notice(5), data: { ...notice(5).data, body: "current" } };
    applyEvent(store, channel, created.type, created);
    expect(store.messages(channel)[0]).toMatchObject({ revision: 5, position: 5 });
    applyEvent(store, channel, "chatom.message.updated", {
      ...created, id: "stale-edit", type: "chatom.message.updated", chatomrevision: 4,
      data: { id: created.data.id, channel_id: channel, type: "regular", body: "stale" },
    });
    expect(store.messages(channel)[0]?.body).toBe(created.data.body);
    expect(store.messages(channel)[0]?.revision).toBe(5);
  });
  it("retains server-resolved sender kind through history and replacement snapshots", () => {
    const store = new ChatomStore();
    const row = { ...({ ...MinimalMessage, id: "alias-message", channel_id: channel, sender: { type: "bot", id: "assistant" } }), sender_kind: "agent" as const, visible: true, deleted: false };
    store.upsertMessages(channel, [row]);
    expect(store.snapshot().messages[channel]?.[row.id]?.sender_kind).toBe("agent");
    const replacement = snapshot(1);
    replacement.messages = [row];
    store.replaceRecoverySnapshot(channel, replacement);
    expect(store.snapshot().messages[channel]?.[row.id]?.sender_kind).toBe("agent");
  });
  it("preserves live wire origin for a recovery snapshot without sender_kind only while the sender identity matches", () => {
    const store = new ChatomStore();
    const payload = { ...notice(1), chatomorigin: "agent" as const, data: { ...notice(1).data, sender: { type: "bot", id: "assistant" } } };
    applyEvent(store, channel, payload.type, payload);
    const replacement = snapshot(1);
    const row = { ...({ ...MinimalMessage, id: payload.data.id, channel_id: channel, sender: payload.data.sender }), visible: true, deleted: false };
    replacement.messages = [row];
    store.replaceRecoverySnapshot(channel, replacement);
    expect(store.snapshot().messages[channel]?.[row.id]?.chatomorigin).toBe("agent");
    replacement.messages = [{ ...row, sender: { type: "user", id: "different" } }];
    store.replaceRecoverySnapshot(channel, replacement);
    expect(store.snapshot().messages[channel]?.[row.id]?.chatomorigin).toBeUndefined();
  });
  it("keeps successive positions current and event ids idempotent", () => {
    const { chat, recover, emit } = setup();
    emit(notice(1)); emit(notice(2));
    const state = chat.store.snapshot();
    emit(notice(2));
    expect(chat.store.snapshot()).toBe(state);
    expect(chat.store.messages(channel)).toHaveLength(2);
    expect(chat.store.recovery(channel)).toBe("current");
    expect(recover).not.toHaveBeenCalled();
    chat.disconnect();
  });
  it("requests and installs a replacement snapshot after a gap", async () => {
    const { chat, recover, emit } = setup();
    recover.mockResolvedValue(snapshot(4));
    emit(notice(1)); emit(notice(4));
    expect(chat.store.recovery(channel)).toBe("gap");
    expect(recover).toHaveBeenCalledOnce();
    emit({ ...notice(99), type: "chatom.message.future", data: { future: true } });
    await vi.waitFor(() => { expect(chat.store.recovery(channel)).toBe("current"); });
    expect(chat.store.messages(channel)).toEqual([]);
    expect(chat.store.snapshot().unknownEvents?.count).toBe(1);
    emit(notice(5));
    expect(recover).toHaveBeenCalledOnce();
    chat.disconnect();
  });
  it("records an unknown envelope without advancing position or requesting recovery", () => {
    const { chat, recover, emit } = setup();
    const hook = vi.fn();
    chat.store.onUnknownEvent(hook);
    emit(notice(1));
    const unknown = { ...notice(99), type: "chatom.future.created", data: { extra: true } };
    emit(unknown); emit(unknown);
    expect(chat.store.snapshot().unknownEvents).toEqual({ kind: "unknown", count: 1, lastEnvelope: unknown });
    expect(hook).toHaveBeenCalledOnce();
    expect(hook).toHaveBeenCalledWith(unknown);
    emit({ ...notice(2), data: { ...notice(2).data, extra: { arbitrary: true } } });
    expect(chat.store.recovery(channel)).toBe("current");
    expect(recover).not.toHaveBeenCalled();
    chat.disconnect();
  });
  it("reconciles after open → closed → open", async () => {
    const { chat, transport, recover } = setup();
    transport.drop(); transport.restore();
    await vi.waitFor(() => { expect(recover).toHaveBeenCalledOnce(); });
    expect(chat.store.channel(channel)?.id).toBe(channel);
    chat.disconnect();
  });
  it("reports malformed CE and known data before consuming id or position", () => {
    const store = new ChatomStore();
    const onNotice = vi.fn();
    const transport = new FakeTransport();
    const chat = new ChatomChat({ client: new ChatomClient({ baseUrl: "https://chatom.test" }), store, transport, onNotice });
    chat.ensureChannelSubscription(channel);
    for (const malformed of [null, {}, { ...notice(99), specversion: "2.0" }, { ...notice(99), data: { id: 1 } }, { ...notice(99), chatomposition: NaN }]) {
      transport.emit(channelName(channel), "chatom.message.created", malformed);
      expect(onNotice).toHaveBeenLastCalledWith("malformed", malformed);
    }
    transport.emit(channelName(channel), "chatom.message.created", { ...notice(1, "event-99"), extra: true, data: { ...notice(1).data, future: "allowed" } });
    expect(store.messages(channel)).toHaveLength(1);
    expect(store.recovery(channel)).toBe("current");
    transport.emit(channelName(channel), "chatom.message.created", { ...notice(1, "event-99"), source: "chatom://other", data: { ...notice(1).data, id: "other-source" } });
    expect(store.messages(channel)).toHaveLength(2);
    chat.disconnect();
  });
});
