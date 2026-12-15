/**
 * `useSendMessage` — the composer action layer for one channel.
 *
 * Thin wrapper over `ChannelHandle.send` / `.retry`: the optimistic placeholder,
 * dedup-by-`client_message_id` and failure marking all live in `@axiomasoft/chatom`.
 * Here we only track a `sending` flag and surface the last send error, and we
 * await the handle's `result` so a `send()` caller can react to the settled
 * server message (or a rejection).
 */

import { readonly, ref, toValue, type MaybeRefOrGetter, type Ref } from "vue";
import type {
  ChannelId,
  Message,
  SendMessageInput,
} from "@axiomasoft/chatom";
import { useChatom } from "./useChatom.js";

/** What {@link useSendMessage} returns. */
export interface UseSendMessage {
  /** True while a `send`/`retry` REST round-trip is in flight. */
  sending: Readonly<Ref<boolean>>;
  /** The error from the most recent send/retry, if it failed. */
  error: Readonly<Ref<unknown>>;
  /**
   * Send a message optimistically. Accepts a plain string (→ `{ body }`) or a
   * full {@link SendMessageInput}. The optimistic row appears synchronously; the
   * returned promise settles with the server message.
   */
  send: (input: string | SendMessageInput) => Promise<Message>;
  /** Retry a previously-failed optimistic message by its local id. */
  retry: (localId: string) => Promise<Message | undefined>;
}

export function useSendMessage(
  channelId: MaybeRefOrGetter<ChannelId>,
): UseSendMessage {
  const chat = useChatom();
  const sending = ref(false);
  const error = ref<unknown>(null);
  let inFlight = 0;

  async function send(input: string | SendMessageInput): Promise<Message> {
    inFlight += 1;
    sending.value = true;
    error.value = null;
    try {
      const handle = chat.channel(toValue(channelId)).send(input);
      return await handle.result;
    } catch (err: unknown) {
      error.value = err;
      throw err;
    } finally {
      inFlight -= 1;
      sending.value = inFlight > 0;
    }
  }

  async function retry(localId: string): Promise<Message | undefined> {
    inFlight += 1;
    sending.value = true;
    error.value = null;
    try {
      const handle = chat.channel(toValue(channelId)).retry(localId);
      if (handle === undefined) {
        return undefined;
      }
      return await handle.result;
    } catch (err: unknown) {
      error.value = err;
      throw err;
    } finally {
      inFlight -= 1;
      sending.value = inFlight > 0;
    }
  }

  return {
    sending: readonly(sending),
    error: readonly(error),
    send,
    retry,
  };
}
