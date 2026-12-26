/**
 * Internal realtime ingestion and snapshot recovery controller for
 * {@link ChatomChat}. Unifies event buffering, gap detection, checkpointed
 * recovery fetches, and buffered notice replay across channel and user
 * subscriptions.
 */

import type { ChatomClient } from "./client.js";
import type { ChannelId } from "./types.js";
import type { ChatomStore } from "./store.js";
import type { MessageHydrator } from "./hydration.js";
import { KNOWN_EVENT_TYPES, type ChatomEvent, type UnknownChatomEvent } from "../generated/events.js";
import { applyEvent, isChatomEnvelope } from "./realtime.js";
import { required } from "./store/messageWindow.js";

export interface RecoveryControllerHost {
  readonly client: ChatomClient;
  readonly store: ChatomStore;
  readonly hydrator: MessageHydrator;
  readonly space: string | undefined;
  readonly pageSize: number;
  readonly onNotice: ((event: string, payload: unknown) => void) | undefined;
  readonly eventHandlers: Record<string, (event: UnknownChatomEvent, store: ChatomStore) => void> | undefined;
  isSubscribed(channelId: ChannelId): boolean;
  isActorTransitioning(): boolean;
  getActorVersion(): number;
  currentReadFence(channelId: ChannelId): () => boolean;
  invalidateHistory(channelId: ChannelId): void;
  onChannelCleared(channelId: ChannelId): void;
}

export class ChannelRecoveryController {
  private readonly requests = new Map<ChannelId, Promise<void>>();
  private readonly buffers = new Map<
    ChannelId,
    { event: string; payload: unknown }[]
  >();
  private readonly checkpoints = new Map<ChannelId, string>();

  constructor(private readonly host: RecoveryControllerHost) {}

  /**
   * Unified realtime ingestion path for both channel-scoped and user-scoped
   * events: buffer while a recovery snapshot is in flight, otherwise apply
   * immediately and trigger recovery when the store detects a gap.
   */
  ingestEvent(channelId: ChannelId, event: string, payload: unknown): void {
    const buffer = this.buffers.get(channelId);
    if (buffer) {
      buffer.push({ event, payload });
      return;
    }
    applyEvent(this.host.store, channelId, event, payload, this.host.onNotice, this.host.eventHandlers);
    if (this.host.store.recovery(channelId) === "gap") {
      void this.recoverChannel(channelId).catch(() => {
        // The gap flag remains set so the next reconnect or notice retries.
      });
    }
  }

  /** Clear in-flight recovery state for a channel and report whether buffered notices were discarded. */
  dropChannel(channelId: ChannelId): boolean {
    const discardedRecovery = this.buffers.has(channelId);
    this.requests.delete(channelId);
    this.buffers.delete(channelId);
    return discardedRecovery;
  }

  /** Reset checkpoints and mark buffered channels as needing recovery on actor change. */
  resetForActorChange(): void {
    this.checkpoints.clear();
    for (const channelId of this.buffers.keys()) {
      this.host.store.requireRecovery(channelId);
    }
    this.requests.clear();
    this.buffers.clear();
  }

  /** Clear all recovery state on full disconnect. */
  resetAll(): void {
    this.buffers.clear();
    this.requests.clear();
    this.checkpoints.clear();
  }

  /** Recover gaps detected after an action has left the realtime callback. */
  recoverActionGap(channelId: ChannelId, actorVersion: number): void {
    if (
      this.host.isActorTransitioning() ||
      this.host.getActorVersion() !== actorVersion ||
      !this.host.isSubscribed(channelId)
    ) {
      return;
    }
    const isCurrent = this.host.currentReadFence(channelId);
    const alreadyRecovering = this.requests.has(channelId);
    void this.recoverChannel(channelId)
      .then(() => {
        if (
          !alreadyRecovering ||
          !isCurrent() ||
          this.host.getActorVersion() !== actorVersion ||
          !this.host.isSubscribed(channelId)
        ) {
          return;
        }
        this.host.store.requireRecovery(channelId);
        return this.recoverChannel(channelId);
      })
      .catch(() => {
        /* Leave the gap for a later retry. */
      });
  }

  /** Buffer notices while fetching an authoritative channel replacement snapshot, then replay newer notices. */
  recoverChannel(channelId: ChannelId): Promise<void> {
    if (this.host.isActorTransitioning()) {
      return Promise.reject(new Error("Actor change in progress."));
    }
    const current = this.requests.get(channelId);
    if (current) return current;

    const isCurrentRead = this.host.currentReadFence(channelId);
    const actorVersion = this.host.getActorVersion();
    const isCurrent = () =>
      isCurrentRead() && this.host.getActorVersion() === actorVersion;

    const buffer: { event: string; payload: unknown }[] = [];
    this.buffers.set(channelId, buffer);
    let completed = false;

    const request = (async () => {
      const snapshot = await this.host.client.channels.recover(channelId, {
        limit: this.host.pageSize,
        ...(this.host.space !== undefined ? { space: this.host.space } : {}),
        ...(this.checkpoints.has(channelId)
          ? { checkpoint: required(this.checkpoints.get(channelId)) }
          : {}),
      });
      if (!isCurrent()) return;

      this.checkpoints.set(channelId, snapshot.checkpoint);
      this.host.invalidateHistory(channelId);
      const clear = snapshot.disposition === "clear" || snapshot.channel === null;
      if (clear) {
        this.host.hydrator.cancelChannel(channelId);
        this.requests.delete(channelId);
        this.buffers.delete(channelId);
        this.host.onChannelCleared(channelId);
      }
      this.host.store.replaceRecoverySnapshot(channelId, snapshot);
      if (clear || !isCurrent()) return;

      this.buffers.delete(channelId);
      let needsRefresh = false;
      for (const notice of buffer) {
        if (!isCurrent()) return;
        if (unorderedDurableNotice(notice.payload)) {
          needsRefresh = true;
          continue;
        }
        applyEvent(
          this.host.store,
          channelId,
          notice.event,
          notice.payload,
          this.host.onNotice,
          this.host.eventHandlers,
        );
      }
      if (needsRefresh) this.host.store.requireRecovery(channelId);
      completed = true;
    })();

    this.requests.set(channelId, request);
    void request
      .finally(() => {
        if (this.requests.get(channelId) !== request) return;
        this.buffers.delete(channelId);
        this.requests.delete(channelId);
        if (
          !completed &&
          isCurrent() &&
          (buffer.length > 0 || this.host.isSubscribed(channelId))
        ) {
          this.host.store.requireRecovery(channelId);
        }
        if (
          isCurrent() &&
          completed &&
          this.host.store.recovery(channelId) === "gap" &&
          this.host.isSubscribed(channelId)
        ) {
          void this.recoverChannel(channelId).catch(() => {
            /* No operation is required for this lifecycle callback. */
          });
        }
      })
      .catch(() => {
        /* No operation is required for this lifecycle callback. */
      });

    return request;
  }
}

function unorderedDurableNotice(payload: unknown): boolean {
  if (
    !isChatomEnvelope(payload) ||
    !KNOWN_EVENT_TYPES.includes(payload.type as ChatomEvent["type"]) ||
    !/^(chatom\.)?(reaction\.|member\.|message\.|extension\.|channel\.)/.test(
      payload.type,
    )
  ) {
    return false;
  }
  if (typeof payload !== "object") return true;
  const envelope = payload as Record<string, unknown>;
  return (
    typeof envelope.chatomrevision !== "number" &&
    typeof envelope.chatomposition !== "number"
  );
}
