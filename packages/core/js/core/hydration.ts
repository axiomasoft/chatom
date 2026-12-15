/**
 * Completes messages that a realtime event delivered only partially (`partial: true`, or
 * without the canonical document) from `GET /messages/{id}`.
 *
 * Requests coalesce per message: one read is in flight per id and a later event only raises
 * the revision the answer must reach. A tombstoned id is never resurrected and an answer older
 * than the stored revision is discarded by the store; when the server still lags behind the
 * announced revision after a few reads, the channel falls back to authoritative recovery.
 */

import type { ChatomClient } from "./client.js";
import { ChatomApiError } from "./http.js";
import type { ChatomStore } from "./store.js";
import type { ChannelId, Message, MessageId } from "./types.js";

const MAX_READS = 3;

interface Pending {
  needed: number;
  done: Promise<void>;
  cancelled: boolean;
}

export class MessageHydrator {
  private readonly pending = new Map<string, Pending>();

  constructor(
    private readonly client: ChatomClient,
    private readonly store: ChatomStore,
    private readonly space?: string,
  ) {}

  /** Wire this hydrator into the store; returns the teardown. */
  attach(): () => void {
    this.store.setMessageHydration((channelId, messageId, revision) => {
      void this.hydrate(channelId, messageId, revision);
    });
    return () => {
      this.store.setMessageHydration(null);
      for (const entry of this.pending.values()) entry.cancelled = true;
      this.pending.clear();
    };
  }

  /** Cancel any in-flight message hydrations for a cleared channel. */
  cancelChannel(channelId: ChannelId): void {
    const prefix = `${channelId}\0`;
    for (const [key, entry] of this.pending.entries()) {
      if (key.startsWith(prefix)) {
        entry.cancelled = true;
        this.pending.delete(key);
      }
    }
  }

  /** Cancel every in-flight message hydration (e.g. on actor change). */
  cancelAll(): void {
    for (const entry of this.pending.values()) {
      entry.cancelled = true;
    }
    this.pending.clear();
  }

  /** Resolves once the message reached at least `revision` (or the attempt was abandoned). */
  hydrate(channelId: ChannelId, messageId: MessageId, revision?: number): Promise<void> {
    const key = `${channelId}\0${messageId}`;
    const inFlight = this.pending.get(key);
    if (inFlight !== undefined) {
      inFlight.needed = Math.max(inFlight.needed, revision ?? 0);
      return inFlight.done;
    }
    const entry: Pending = { needed: revision ?? 0, done: Promise.resolve(), cancelled: false };
    entry.done = this.read(channelId, messageId, entry).finally(() => {
      if (this.pending.get(key) === entry) this.pending.delete(key);
    });
    this.pending.set(key, entry);
    return entry.done;
  }

  private async read(channelId: ChannelId, messageId: MessageId, entry: Pending): Promise<void> {
    for (let attempt = 0; attempt < MAX_READS; attempt += 1) {
      const before = this.store.snapshot().messages[channelId]?.[messageId];
      let message: Message;
      try {
        message = await this.client.messages.get(messageId, this.space === undefined ? {} : { space: this.space });
        if (entry.cancelled) return;
        if (typeof message.id !== "string") throw new TypeError("Malformed message resource.");
      } catch (error) {
        if (entry.cancelled) return;
        // An authoritative absence invalidates the placeholder left by the earlier notice.
        if (error instanceof ChatomApiError && error.status === 404) {
          this.store.removeMessage(channelId, messageId);
          return;
        }
        const current = this.store.snapshot().messages[channelId]?.[messageId];
        if (before !== undefined && current === undefined) return;
        this.store.requireRecovery(channelId);
        return;
      }
      const current = this.store.snapshot().messages[channelId]?.[messageId];
      // Channel removal/recovery can clear a row without a message tombstone.
      if (before !== undefined && current === undefined) return;
      // These projections can change without advancing the message's own revision.
      // Re-read instead of overwriting a newer reaction or node event with an older GET.
      if (before !== undefined && current !== undefined &&
        (before.nodes !== current.nodes || before.reaction_summary !== current.reaction_summary)) continue;
      if (this.store.applyHydratedMessage(channelId, message) === "deleted") return;
      if (message.revision >= entry.needed) return;
    }
    this.store.requireRecovery(channelId);
  }
}
