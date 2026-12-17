import type { ChatomChat, Message, OptimisticSend } from "@axiomasoft/chatom";

const RECEIPT_WINDOW_MS = 5 * 60 * 1000;

interface Receipt {
  clientMessageId: string;
  timer: ReturnType<typeof setTimeout>;
  confirm(authorized: () => boolean): void;
}

type Acknowledgement = Pick<Message, "id" | "channel_id" | "client_message_id">;

interface ChannelReceipts {
  pending: Map<string | symbol, Receipt>;
  acknowledge(message: Acknowledgement): void;
  close(): void;
}

const receipts = new WeakMap<AbortSignal, Map<string, ChannelReceipts>>();

export function hasComposerReceipt(signal: AbortSignal, channelId: string, key: string): boolean {
  return receipts.get(signal)?.get(channelId)?.pending.has(key) ?? false;
}

export function trackComposerReceipt(
  chat: ChatomChat,
  signal: AbortSignal,
  channelId: string,
  send: OptimisticSend,
  confirm: Receipt["confirm"],
  key: string | symbol = Symbol(send.clientMessageId),
): void {
  if (signal.aborted) return;

  let channels = receipts.get(signal);
  if (!channels) {
    channels = new Map();
    receipts.set(signal, channels);
  }
  let channel = channels.get(channelId);
  if (!channel) {
    const actorVersion = chat.currentActorVersion;
    const authorized = () => !signal.aborted &&
      chat.currentActorVersion === actorVersion;

    const pending = new Map<string | symbol, Receipt>();
    const messages = chat.store.selectMessages(channelId);
    const observe = (rows: ReturnType<typeof messages.get>) => {
      for (const row of rows) {
        if (row._local === undefined) acknowledge(row);
      }
    };
    const stop = messages.subscribe(observe);
    const channelTrackers = channels;
    let watching = false;
    let closed = false;

    function close(): void {
      if (closed) return;
      closed = true;
      stop();
      signal.removeEventListener("abort", close);
      for (const receipt of pending.values()) clearTimeout(receipt.timer);
      pending.clear();
      channelTrackers.delete(channelId);
      if (watching) chat.releaseChannelWatch(channelId);
    }

    function acknowledge(message: Acknowledgement): void {
      if (!authorized()) {
        close();
        return;
      }
      if (message.channel_id !== channelId || !message.id || !message.client_message_id) return;
      for (const [receiptKey, receipt] of pending) {
        if (receipt.clientMessageId !== message.client_message_id) continue;
        clearTimeout(receipt.timer);
        pending.delete(receiptKey);
        if (pending.size === 0) close();
        receipt.confirm(authorized);
        return;
      }
    }

    channel = { pending, acknowledge, close };
    channels.set(channelId, channel);
    signal.addEventListener("abort", close, { once: true });
    try {
      chat.acquireChannelWatch(channelId);
      watching = true;
    } catch {
      // REST and any rows already in the store can still confirm the send.
    }
  }

  const tracker = channel;
  const timer = setTimeout(() => {
    tracker.pending.delete(key);
    if (tracker.pending.size === 0) tracker.close();
  }, RECEIPT_WINDOW_MS);
  tracker.pending.set(key, { clientMessageId: send.clientMessageId, timer, confirm });

  // An ACK can already be in the store when a transport delivers synchronously.
  for (const row of chat.store.messages(channelId)) {
    if (row._local === undefined) tracker.acknowledge(row);
  }
  void send.result.then((message: Message | undefined) => {
    if (message) tracker.acknowledge(message);
  }, () => {
    // The failed optimistic row owns retry, including the original id and body.
  });
}
