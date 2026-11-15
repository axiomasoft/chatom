/**
 * `useMessageActions` — the action layer for one message.
 *
 * A thin, reactive wrapper over `ChannelHandle` that the `MessageActions` menu
 * and edit-in-place mode drive: edit, delete (with scope), pin/unpin. Ownership
 * (`isOwn`) is derived from the acting actor identifier so the UI can gate "edit"/"delete
 * for everyone" — but the AUTHORITATIVE permission lives on the server: the UI
 * simply issues the call and surfaces the error if the core rejects it (e.g. a
 * delete-for-everyone without the grant).
 *
 * `delete` defaults to `self` scope; a caller passes `"everyone"` for a moderation
 * delete (the server enforces the grant). Edits go through `messages.edit`; the
 * store reflects the resulting `message.updated` broadcast.
 */

import { computed, toValue, type MaybeRefOrGetter, type Ref } from "vue";
import type { ChannelId, DeleteScope, Message, MessageId } from "@axiomasoft/chatom";
import { useChatom } from "./useChatom.js";

/** What {@link useMessageActions} returns. */
export interface UseMessageActions {
  /** True when the acting user authored this message (gates own-only actions). */
  isOwn: Readonly<Ref<boolean>>;
  /** Persist an edited body (`PATCH messages/{id}`). */
  edit: (body: string) => Promise<Message>;
  /** Delete the message; `scope` defaults to `self`. */
  remove: (scope?: DeleteScope) => Promise<void>;
  /** Pin the message (`POST messages/{id}/pin`). */
  pin: () => Promise<void>;
  /** Unpin the message (`DELETE messages/{id}/pin`). */
  unpin: () => Promise<void>;
}

export function useMessageActions(
  channelId: MaybeRefOrGetter<ChannelId>,
  messageId: MaybeRefOrGetter<MessageId>,
  /** The author id of the message, to derive ownership. */
  senderId: MaybeRefOrGetter<string>,
  /**
   * The author type. The acting session is `user:` plus `effectiveUserId`.
   * Without the type, an agent that reuses that id is treated as the user.
   */
  senderType?: MaybeRefOrGetter<string>,
): UseMessageActions {
  const chat = useChatom();

  const isOwn = computed(() => {
    const me = chat.effectiveUserId;
    if (me === undefined || toValue(senderId) !== me) {
      return false;
    }
    return senderType === undefined || toValue(senderType) === "user";
  });

  function handle() {
    return chat.channel(toValue(channelId));
  }

  return {
    isOwn,
    edit: (body: string) => handle().edit(toValue(messageId), body),
    remove: (scope: DeleteScope = "self") =>
      handle().deleteMessage(toValue(messageId), scope),
    pin: () => handle().pin(toValue(messageId)),
    unpin: () => handle().unpin(toValue(messageId)),
  };
}
