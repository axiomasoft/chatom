/**
 * `useSendMessage` — the composer action layer for one channel.
 *
 * Thin wrapper over `ChannelHandle.send` / `.retry`: the optimistic placeholder,
 * dedup-by-`client_message_id` and failure marking all live in `@axiomasoft/chatom`.
 * Here we only track a `sending` flag and surface the last send error, and we
 * await the handle's `result` so a `send()` caller can react to the settled
 * server message (or a rejection).
 */

import { useMemo, useRef, useState } from "react";
import type { ChannelId, Message, SendMessageInput } from "@axiomasoft/chatom";
import { useChatom } from "../context.js";

/** What {@link useSendMessage} returns. */
export interface UseSendMessage {
  /** True while a `send`/`retry` REST round-trip is in flight. */
  sending: boolean;
  /** The error from the most recent send/retry, if it failed. */
  error: unknown;
  /**
   * Send a message optimistically. Accepts a plain string (→ `{ body }`) or a
   * full {@link SendMessageInput}. The optimistic row appears synchronously; the
   * returned promise settles with the server message.
   */
  send: (input: string | SendMessageInput) => Promise<Message>;
  /** Retry a previously-failed optimistic message by its local id. */
  retry: (localId: string) => Promise<Message | undefined>;
}

export function useSendMessage(channelId: ChannelId): UseSendMessage {
  const chat = useChatom();
  const handle = useMemo(() => chat.channel(channelId), [chat, channelId]);

  const inFlight = useRef(0);
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<unknown>(null);

  async function track<T>(fn: () => Promise<T>): Promise<T> {
    inFlight.current += 1;
    setSending(true);
    setError(null);
    try {
      return await fn();
    } catch (err: unknown) {
      setError(err);
      throw err;
    } finally {
      inFlight.current -= 1;
      setSending(inFlight.current > 0);
    }
  }

  return {
    sending,
    error,
    send: (input) => track(() => handle.send(input).result),
    retry: (localId) => track(async () => handle.retry(localId)?.result),
  };
}
