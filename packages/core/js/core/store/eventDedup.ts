/**
 * Bounded event deduplication, message-deletion tombstones, and locally
 * initiated extension-action echo tracking for {@link ChatomStore}.
 */

import type { ChannelId, MessageId } from "../types.js";

/** Max remembered own-action idempotency keys before the oldest is evicted. */
const OWN_ECHO_CAP = 256;
/** Max remembered event ids for realtime deduplication. */
const MAX_SEEN_EVENTS = 500;
/** Max remembered message deletion tombstones before the oldest is evicted. */
const MAX_TOMBSTONES = 2000;

export interface ExtensionEchoTarget {
  channelId: ChannelId;
  messageId: MessageId;
  instanceId: string;
}

function addBounded(set: Set<string>, value: string, cap: number): void {
  if (set.has(value)) return;
  set.add(value);
  if (set.size > cap) {
    for (const oldest of set) {
      set.delete(oldest);
      break;
    }
  }
}

function echoKey(key: string, target?: ExtensionEchoTarget): string {
  return JSON.stringify(
    target ? [key, target.channelId, target.messageId, target.instanceId] : [key],
  );
}

function messageKey(channelId: ChannelId, messageId: MessageId): string {
  return `${channelId}\0${messageId}`;
}

export class EventDedupTracker {
  private readonly ownActionEchoes = new Set<string>();
  private readonly seenEventIds = new Set<string>();
  private readonly deletedMessages = new Set<string>();

  /** True when this event id was not seen before. */
  acceptEvent(eventId: string): boolean {
    if (this.seenEventIds.has(eventId)) {
      return false;
    }
    addBounded(this.seenEventIds, eventId, MAX_SEEN_EVENTS);
    return true;
  }

  isMessageDeleted(channelId: ChannelId, messageId: MessageId): boolean {
    return this.deletedMessages.has(messageKey(channelId, messageId));
  }

  markMessageDeleted(channelId: ChannelId, messageId: MessageId): void {
    addBounded(
      this.deletedMessages,
      messageKey(channelId, messageId),
      MAX_TOMBSTONES,
    );
  }

  clearMessageDeleted(channelId: ChannelId, messageId: MessageId): void {
    this.deletedMessages.delete(messageKey(channelId, messageId));
  }

  clearChannelDeleted(channelId: ChannelId): void {
    const prefix = `${channelId}\0`;
    for (const key of this.deletedMessages) {
      if (key.startsWith(prefix)) {
        this.deletedMessages.delete(key);
      }
    }
  }

  markOwnExtensionAction(
    idempotencyKey: string,
    target?: ExtensionEchoTarget,
  ): void {
    addBounded(
      this.ownActionEchoes,
      echoKey(idempotencyKey, target),
      OWN_ECHO_CAP,
    );
  }

  isOwnExtensionAction(
    idempotencyKey: string,
    target?: ExtensionEchoTarget,
  ): boolean {
    if (target === undefined) {
      for (const entry of this.ownActionEchoes) {
        if ((JSON.parse(entry) as string[])[0] === idempotencyKey) return true;
      }
      return false;
    }
    return (
      this.ownActionEchoes.has(echoKey(idempotencyKey)) ||
      this.ownActionEchoes.has(echoKey(idempotencyKey, target))
    );
  }

  clearOwnExtensionActions(): void {
    this.ownActionEchoes.clear();
  }
}

const trackersByOwner = new WeakMap<object, EventDedupTracker>();

export function registerDedupTracker(
  owner: object,
  tracker: EventDedupTracker,
): void {
  trackersByOwner.set(owner, tracker);
}

export function clearRegisteredOwnActionEchoes(owner: object): void {
  trackersByOwner.get(owner)?.clearOwnExtensionActions();
}
