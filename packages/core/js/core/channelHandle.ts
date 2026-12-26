/**
 * Per-channel handle: a reactive slice of the store plus the channel's actions.
 * Cheap to construct — it holds no state of its own beyond the channel id.
 */

import type {
  ChannelId,
  ChannelMember,
  Message,
  MessageId,
  SendMessageInput,
  UserId,
} from "./types.js";
import type { ChannelCursor, StoredMessage } from "./store.js";
import { channelName, type Unsubscribe } from "./transport.js";
import { editDocumentText } from "./documentEdit.js";
import { applyEvent } from "./realtime.js";
import {
  retryOptimistic,
  sendOptimistic,
  type OptimisticSend,
} from "./optimistic.js";
import {
  dispatchExtensionAction,
  type ExtensionActionDispatch,
  type ExtensionActionOptions,
} from "./extensionActions.js";
import type { ReadableSignal } from "./signal.js";
import type { ChatomChat } from "./chat.js";

/**
 * Per-channel handle: a reactive slice of the store plus the channel's actions.
 * Cheap to construct — it holds no state of its own beyond the channel id.
 */
export class ChannelHandle {
  constructor(
    private readonly chat: ChatomChat,
    readonly id: ChannelId,
  ) {}

  /** A signal of this channel's messages (newest-first). */
  get messages(): ReadableSignal<readonly StoredMessage[]> {
    return this.chat.store.selectMessages(this.id);
  }

  /** A signal of this channel's typing user ids. */
  get typing(): ReadableSignal<readonly UserId[]> {
    return this.chat.store.selectTyping(this.id);
  }

  /** A signal of this channel's online presence ids. */
  get presence(): ReadableSignal<readonly UserId[]> {
    return this.chat.store.selectPresence(this.id);
  }

  /** A signal of this channel's cursor/pagination state. */
  get cursor(): ReadableSignal<ChannelCursor> {
    return this.chat.store.selectCursor(this.id);
  }

  /** The current member roster (snapshot). */
  members(): ChannelMember[] {
    return this.chat.store.members(this.id);
  }

  /**
   * Subscribe, buffer live notices, install a snapshot, then replay newer notices.
   */
  async watch(): Promise<{
    messages: ReadableSignal<readonly StoredMessage[]>;
    unsubscribe: Unsubscribe;
  }> {
    const isCurrent = this.chat.currentReadFence(this.id);
    this.chat.acquireChannelWatch(this.id);
    try {
      await this.chat.recoverChannel(this.id);
    } catch (error) {
      if (isCurrent()) this.chat.releaseChannelWatch(this.id);
      throw error;
    }
    let released = false;
    return {
      messages: this.messages,
      unsubscribe: () => {
        if (released) return;
        released = true;
        if (isCurrent()) this.chat.releaseChannelWatch(this.id);
      },
    };
  }

  /** Load the first (newest) history page and set the cursor. */
  async loadFirstPage(): Promise<void> {
    await this.chat.loadHistoryPage(this.id, null);
  }

  /**
   * Load the next older page via the stored cursor and merge it (dedup by id).
   * No-op (returns `false`) when there is no more history.
   */
  async loadMore(): Promise<boolean> {
    const current = this.chat.store.cursor(this.id);
    if (current.loaded && !current.hasMore) {
      return false;
    }
    return this.chat.loadHistoryPage(this.id, current.nextCursor);
  }

  /**
   * Send a message optimistically. Accepts a plain string (becomes `{ body }`)
   * or a full {@link SendMessageInput}. Requires a known actor identifier.
   */
  send(input: string | SendMessageInput): OptimisticSend {
    const actor = this.chat.effectiveActor;
    if (actor === undefined) {
      throw new Error(
        "ChatomChat.send requires an actor identifier. Pass `actor` or `userId` to the options or call setActor()/setUser().",
      );
    }
    const payload: SendMessageInput =
      typeof input === "string" ? { body: input } : input;

    return sendOptimistic(this.chat.client, this.chat.store, this.id, payload, {
      senderId: actor.id,
      sender: actor,
      ...(this.chat.idFactory !== undefined
        ? { generateId: this.chat.idFactory }
        : {}),
      ...(this.chat.effectiveSpace !== undefined
        ? { space: this.chat.effectiveSpace }
        : {}),
    });
  }

  /** Retry a previously-failed optimistic message by its local id. */
  retry(localId: string): OptimisticSend | undefined {
    const actor = this.chat.effectiveActor;
    if (actor === undefined) {
      throw new Error("ChatomChat.retry requires an actor identifier.");
    }
    return retryOptimistic(
      this.chat.client,
      this.chat.store,
      this.id,
      localId,
      {
        senderId: actor.id,
        sender: actor,
        ...(this.chat.idFactory !== undefined
          ? { generateId: this.chat.idFactory }
          : {}),
        ...(this.chat.effectiveSpace !== undefined
          ? { space: this.chat.effectiveSpace }
          : {}),
      },
    );
  }

  /**
   * Add a reaction. The REST call is idempotent; the store also updates live off
   * the `reaction.added` broadcast, so we let the broadcast drive the summary and
   * only await the REST acknowledgement here.
   */
  async react(messageId: MessageId, emoji: string): Promise<void> {
    await this.chat.client.reactions.add(
      messageId,
      { emoji },
      this.spaceOpts(),
    );
  }

  /** Remove a reaction (REST; store reflects the `reaction.removed` broadcast). */
  async unreact(messageId: MessageId, emoji: string): Promise<void> {
    await this.chat.client.reactions.remove(
      messageId,
      { emoji },
      this.spaceOpts(),
    );
  }

  /**
   * Dispatch an optimistic action and reconcile its actor projection. A crossed
   * update triggers receipt-only replay; failed confirmation marks recovery.
   */
  extensionAction(
    messageId: MessageId,
    instanceId: string,
    options: ExtensionActionOptions,
  ): ExtensionActionDispatch {
    const actorVersion = this.chat.currentActorVersion;
    return dispatchExtensionAction(
      this.chat.client,
      this.chat.store,
      this.id,
      messageId,
      instanceId,
      {
        ...options,
        ...(this.chat.effectiveSpace !== undefined &&
        options.space === undefined
          ? { space: this.chat.effectiveSpace }
          : {}),
      },
      () => { this.chat.recoverActionGap(this.id, actorVersion); },
      () => this.chat.currentActorVersion === actorVersion,
    );
  }

  /** Pin a message (REST). */
  async pin(messageId: MessageId): Promise<void> {
    await this.chat.client.pins.pin(messageId, this.spaceOpts());
  }

  /** Unpin a message (REST). */
  async unpin(messageId: MessageId): Promise<void> {
    await this.chat.client.pins.unpin(messageId, this.spaceOpts());
  }

  /** Edit a message (REST; store reflects the `message.updated` broadcast). */
  async edit(messageId: MessageId, body: string): Promise<Message> {
    const message = this.chat.store.snapshot().messages[this.id]?.[messageId];
    const content = message?.content;
    return this.chat.client.messages.edit(
      messageId,
      {
        ...(content === undefined || content === null
          ? { body }
          : { content: editDocumentText(content, message?.body ?? "", body) }),
        revision: this.messageRevision(messageId),
      },
      this.spaceOpts(),
    );
  }

  /** Delete a message (REST; store reflects the `message.deleted` broadcast). */
  async deleteMessage(
    messageId: MessageId,
    scope?: "self" | "everyone",
  ): Promise<void> {
    await this.chat.client.messages.delete(messageId, {
      revision: this.messageRevision(messageId),
      ...(scope !== undefined ? { scope } : {}),
      ...this.spaceOpts(),
    });
  }

  private messageRevision(messageId: MessageId): number {
    const revision =
      this.chat.store.snapshot().messages[this.id]?.[messageId]?.revision;
    if (revision === undefined) {
      throw new Error(
        `Message ${messageId} has no revision in the channel store.`,
      );
    }
    return revision;
  }

  /** Advance the watermark (REST; store reflects the `message.read` broadcast). */
  async markRead(upTo?: MessageId): Promise<void> {
    const result = await this.chat.client.reads.mark(
      this.id,
      upTo !== undefined ? { up_to: upTo } : {},
      this.spaceOpts(),
    );
    const me = this.chat.effectiveActor;
    if (me !== undefined) {
      // The read response supplies a count, not the committed watermark (a stale upTo may be a no-op).
      this.chat.store.applyMessageRead(this.id, me, undefined, result.unread_count);
    }
  }

  /** Signal typing start (REST → presence broadcast). */
  async startTyping(): Promise<void> {
    await this.chat.client.typing.start(this.id, this.spaceOpts());
  }

  /** Signal typing stop (REST → presence broadcast). */
  async stopTyping(): Promise<void> {
    await this.chat.client.typing.stop(this.id, this.spaceOpts());
  }

  /** Apply a single raw broadcast event to the store (escape hatch / tests). */
  applyEvent(event: string, payload: unknown): void {
    applyEvent(this.chat.store, this.id, event, payload);
  }

  /** The presence channel name this channel's typing events arrive on. */
  presenceChannel(): string {
    return channelName(this.id, this.chat.effectiveSpace, this.chat.effectiveTenant);
  }

  private spaceOpts(): { space?: string } {
    return this.chat.effectiveSpace !== undefined
      ? { space: this.chat.effectiveSpace }
      : {};
  }
}
