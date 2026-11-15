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
import { useSendMessage } from "../hooks/useSendMessage.js";

/** Props for {@link MessageInput}. */
export interface MessageInputProps {
  /** The channel to send into. */
  channelId: string;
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
  placeholder,
  onTyping,
  onTypingStop,
  onSent,
}: MessageInputProps): ReactNode {
  const { send, sending, error } = useSendMessage(channelId);
  const [draft, setDraft] = useState("");
  const draftRef = useRef(draft);
  useLayoutEffect(() => { draftRef.current = draft; }, [draft]);
  const typingCallbacks = useRef({ onTyping, onTypingStop });
  useLayoutEffect(() => { typingCallbacks.current = { onTyping, onTypingStop }; }, [onTyping, onTypingStop]);
  const typingSignalled = useRef(false);
  const typingRefresh = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);

  const canSend = !sending && draft.trim().length > 0;

  function refreshTyping(): void {
    if (typingRefresh.current !== undefined) return;
    typingRefresh.current = setTimeout(() => {
      typingRefresh.current = undefined;
      if (draftRef.current.trim().length === 0) {
        return;
      }
      typingCallbacks.current.onTyping?.();
      refreshTyping();
    }, 4000);
  }

  const stopTypingSignal = useCallback((): void => {
    if (typingRefresh.current !== undefined) {
      clearTimeout(typingRefresh.current);
      typingRefresh.current = undefined;
    }
    if (!typingSignalled.current) {
      return;
    }
    typingSignalled.current = false;
    typingCallbacks.current.onTypingStop?.();
  }, []);

  function onInput(value: string): void {
    setDraft(value);
    if (value.trim().length > 0) {
      if (!typingSignalled.current) {
        typingSignalled.current = true;
        typingCallbacks.current.onTyping?.();
      }
      refreshTyping();
      return;
    }
    stopTypingSignal();
  }

  useLayoutEffect(() => stopTypingSignal, [channelId, stopTypingSignal]);

  async function submit(): Promise<void> {
    const body = draft.trim();
    if (body.length === 0 || sending) {
      return;
    }
    setDraft("");
    stopTypingSignal();
    try {
      await send(body);
      onSent?.();
    } catch {
      // The failed optimistic row + `error` already surface the failure.
    }
  }

  function onKeydown(event: KeyboardEvent<HTMLTextAreaElement>): void {
    if (event.key === "Enter" && !event.shiftKey) {
      event.preventDefault();
      void submit();
    }
  }

  return (
    <form
      className="chatom-message-input"
      onSubmit={(e) => {
        e.preventDefault();
        void submit();
      }}
    >
      <div className="chatom-message-input__row">
        <textarea
          className="chatom-message-input__textarea"
          data-testid="composer-input"
          placeholder={placeholder ?? "Write a message…"}
          rows={1}
          value={draft}
          onChange={(e) => { onInput(e.target.value); }}
          onKeyDown={onKeydown}
        />
        <button
          type="submit"
          className="chatom-message-input__send"
          data-testid="composer-send"
          disabled={!canSend}
        >
          Send
        </button>
      </div>

      {error ? (
        <span className="chatom-message-input__error">Failed to send.</span>
      ) : null}
    </form>
  );
}
