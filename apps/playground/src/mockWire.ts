import type {
  ActorRef,
  Channel,
  ChatomEvent,
  Envelope,
  Member,
  Message,
  RecoverySnapshot,
} from "@axiomasoft/chatom";

type MockEventType = Extract<ChatomEvent["type"],
  | "chatom.message.created"
  | "chatom.message.updated"
  | "chatom.reaction.added"
  | "chatom.reaction.removed"
  | "chatom.extension.updated"
>;
type MockEventData<T extends MockEventType> = Extract<ChatomEvent, { type: T }>["data"];

let eventSequence = 0;

/** The same generated CE contract accepted by the real realtime bridge. */
export function mockEvent<T extends MockEventType>(
  channelId: string,
  type: T,
  data: MockEventData<T>,
  actor: ActorRef = { type: "user", id: "u-me" },
): Envelope<T, MockEventData<T>> {
  eventSequence += 1;
  return {
    specversion: "1.0",
    id: `playground-${Date.now().toString(36)}-${eventSequence}`,
    source: "chatom://playground/spaces/default",
    type,
    time: new Date().toISOString(),
    datacontenttype: "application/json",
    dataschema: `urn:chatom:event:${type}:1`,
    subject: `channels/${channelId}`,
    chatomspace: "default",
    chatomactor: `${actor.type}:${actor.id}`,
    chatomorigin: "human",
    data,
  };
}

export type MockEmit = <T extends MockEventType>(
  channelId: string,
  type: T,
  data: MockEventData<T>,
  actor?: ActorRef,
) => string; // the emitted envelope id, which a committed action reply reports as event_id

/** Core recovery deliberately omits feature-owned projections. */
export function mockRecovery(
  channel: Channel,
  members: Member[],
  messages: Message[],
): RecoverySnapshot {
  return {
    schema: 1,
    disposition: "replace",
    reason: null,
    checkpoint_verdict: "issued",
    checkpoint: `playground:${channel.id}`,
    replacement: ["channel", "members", "messages", "reactions", "pins", "nodes", "viewer"],
    history_continuation: null,
    history_cursor: null,
    viewer: { last_read_position: null },
    channel: { ...channel },
    members: members.map((member) => ({ ...member, revision: 1 })),
    removed_members: [],
    messages: messages.map((message) => ({
      id: message.id,
      channel_id: message.channel_id,
      sender: message.sender,
      ...(message.sender_kind !== undefined ? { sender_kind: message.sender_kind } : {}),
      type: message.type,
      status: message.status,
      position: message.position,
      revision: message.revision,
      visible: true,
      deleted: false,
      body: message.body,
      content: message.content ?? null,
      created_at: message.created_at,
      updated_at: message.updated_at,
      edited_at: message.edited_at,
      silent: message.silent,
      reply_to_id: message.reply_to_id,
      parent_id: message.parent_id,
      client_message_id: message.client_message_id,
      extra_data: message.extra_data,
    })),
    reactions: messages.flatMap((message) =>
      Object.entries(message.reaction_summary ?? {}).flatMap(([emoji, count]) =>
        Array.from({ length: count }, (_, index) => ({
          id: `${message.id}:${emoji}:${index}`,
          message_id: message.id,
          emoji,
          reactor: { type: "user", id: `seed-reactor-${index}` },
        })),
      ),
    ),
    pins: [],
    nodes: [],
    high_position: 0,
    core_only: true,
  };
}
