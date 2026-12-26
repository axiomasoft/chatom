/**
 * `MessageInput` — the composer.
 *
 * A textarea + submit wired to `useSendMessage`; Enter sends, Shift+Enter inserts
 * a newline. Calls `onTyping` on the first keystroke of a draft so a parent can
 * drive `useTyping().start`. The optimistic placeholder, dedup and failure
 * marking all live in `@axiomasoft/chatom` — this only owns the draft + submit.
 *
 * Reuses the SAME `chatom-message-input*` class hooks as the Vue adapter. The
 * attachment affordance from the Vue composer is deferred (see README).
 */

import { useCallback, useLayoutEffect, useRef, useState, type KeyboardEvent, type ReactNode } from "react";
import { cx, useT } from "../context.js";
import { useSendMessage } from "../hooks/useSendMessage.js";

/** Props for {@link MessageInput}. */
export interface MessageInputProps {
  /** The channel to send into. */
  channelId: string;
  /** Optional extra CSS class on the root element. */
  className?: string | undefined;
  /** Placeholder for the textarea. */
  placeholder?: string | undefined;
  /** Called when the user begins typing a non-empty draft, and again before the server ttl. */
  onTyping?: (() => void) | undefined;
  /** Called when the draft is cleared or the send starts. */
  onTypingStop?: (() => void) | undefined;
  /** Called after a message is successfully sent. */
  onSent?: (() => void) | undefined;
}

export function MessageInput({
  channelId,
  className,
  placeholder,
  onTyping,
  onTypingStop,
  onSent,
}: MessageInputProps): ReactNode {
  const { send, sending, error } = useSendMessage(channelId);
  const t = useT();
  const [draft, setDraft] = useState("");
  const timer = useRef<ReturnType<typeof setInterval> | undefined>(undefined);
  const callbacks = useRef({ onTyping, onTypingStop });
  useLayoutEffect(() => {
    callbacks.current = { onTyping, onTypingStop };
  }, [onTyping, onTypingStop]);

  const stopTypingSignal = useCallback((): void => {
    if (timer.current === undefined) return;
    clearInterval(timer.current);
    timer.current = undefined;
    callbacks.current.onTypingStop?.();
  }, []);

  function onInput(value: string): void {
    setDraft(value);
    if (!value.trim()) {
      stopTypingSignal();
      return;
    }
    if (timer.current !== undefined) return;
    callbacks.current.onTyping?.();
    timer.current = setInterval(() => { callbacks.current.onTyping?.(); }, 4000);
  }

  useLayoutEffect(() => stopTypingSignal, [channelId, stopTypingSignal]);

  async function submit(): Promise<void> {
    const body = draft.trim();
    if (!body || sending) return;
    setDraft("");
    stopTypingSignal();
    try {
      await send(body);
      onSent?.();
    } catch {
      // The failed optimistic row + `error` already surface the failure.
    }
  }

  return (
    <form
      className={cx("chatom-message-input", className)}
      onSubmit={(e) => { e.preventDefault(); void submit(); }}
    >
      <div className="chatom-message-input__row">
        <textarea
          className="chatom-message-input__textarea"
          data-testid="composer-input"
          placeholder={placeholder ?? t("writeMessage", "Write a message…")}
          rows={1}
          value={draft}
          onChange={(e) => { onInput(e.target.value); }}
          onKeyDown={(e: KeyboardEvent<HTMLTextAreaElement>) => {
            if (e.key === "Enter" && !e.shiftKey) { e.preventDefault(); void submit(); }
          }}
        />
        <button
          type="submit"
          className="chatom-message-input__send"
          data-testid="composer-send"
          disabled={sending || !draft.trim()}
        >
          {t("send", "Send")}
        </button>
      </div>

      {error ? (
        <span className="chatom-message-input__error">{t("failedSend", "Failed to send.")}</span>
      ) : null}
    </form>
  );
}
