import { useCallback, useMemo, useRef, useState, type ReactNode } from "react";
import { useChatom, useSelector, type NodeProps } from "@axiomasoft/chatom/react";
import "./style.css";
import type { PollOption } from "../generated/index.js";

/** Votes use the existing channel action API; the host owns refreshed state. */
export function PollRenderer({
  node,
  state,
  channelId,
  messageId,
  instanceId,
}: NodeProps): ReactNode {
  const chat = useChatom();
  const data = { ...node.attrs.data, ...state };
  const question = typeof data.question === "string" ? data.question : "";
  const options = Array.isArray(data.options)
    ? data.options
        .filter(
          (entry: unknown): entry is PollOption =>
            entry != null &&
            typeof entry === "object" &&
            "id" in entry && typeof entry.id === "string" &&
            entry.id.length > 0,
        )
        .map((entry) => ({
          id: entry.id,
          label: typeof entry.label === "string" ? entry.label : entry.id,
        }))
    : [];
  const tallies =
    data.tallies && typeof data.tallies === "object"
      ? (data.tallies as Record<string, unknown>)
      : {};
  const count = (id: string) =>
    typeof tallies[id] === "number" && Number.isFinite(tallies[id])
      ? (tallies[id])
      : 0;
  const total =
    typeof data.totalVotes === "number" && Number.isFinite(data.totalVotes)
      ? data.totalVotes
      : options.reduce((sum, option) => sum + count(option.id), 0);
  const id = instanceId ?? node.attrs.instanceId;
  const selection = useSelector(chat.store.state, useCallback((snapshot) => {
    const poll = snapshot.messages[channelId ?? ""]?.[messageId ?? ""]?.viewer_state?.poll;
    const overlay = isRecord(poll) ? poll[id] : undefined;
    return isRecord(overlay) ? overlay.option_ids : undefined;
  }, [channelId, messageId, id]));
  const scope = useMemo(() => ({ chat, channelId, messageId, id, selection }), [chat, channelId, messageId, id, selection]);
  const [local, setLocal] = useState<{ scope: typeof scope; ids: string[] } | null>(null);
  const voted = local?.scope === scope ? local.ids : normalizeSelection(selection);
  const [pending, setPending] = useState(false);
  const [error, setError] = useState(false);
  const inFlight = useRef(false);
  const closed = data.closed === true;
  async function vote(optionId: string): Promise<void> {
    if (inFlight.current || closed || !channelId || !messageId || !id) return;
    inFlight.current = true;
    setPending(true);
    setError(false);
    const next =
      data.allowMultiselect === true
        ? voted.includes(optionId)
          ? voted.filter((value) => value !== optionId)
          : [...voted, optionId]
        : [optionId];
    try {
      const result = await chat
        .channel(channelId)
        .extensionAction(messageId, id, {
          actionId: "vote",
          value: data.allowMultiselect === true ? [optionId] : optionId,
        }).result;
      setLocal({ scope, ids: typeof result.voted === "string"
          ? [result.voted]
          : Array.isArray(result.voted)
            ? result.voted.filter(
                (value): value is string => typeof value === "string",
              )
            : next });
    } catch {
      setError(true);
    } finally {
      inFlight.current = false;
      setPending(false);
    }
  }
  return (
    <div
      className="chatom-poll"
      data-ext={node.attrs.ext}
      role="group"
      aria-label={question || "Poll"}
    >
      {question && <p className="chatom-poll__question">{question}</p>}
      {closed && (
        <p className="chatom-poll__closed" data-testid="poll-closed">
          Closed
        </p>
      )}
      <ul className="chatom-poll__options">
        {options.map((option) => (
          <li
            key={option.id}
            className={`chatom-poll__option${voted.includes(option.id) ? " chatom-poll__option--voted" : ""}`}
          >
            <button
              type="button"
              className="chatom-poll__control"
              role={data.allowMultiselect === true ? "checkbox" : "radio"}
              aria-checked={voted.includes(option.id)}
              disabled={pending || closed || !channelId || !messageId || !id}
              onClick={() => void vote(option.id)}
            >
              <span className="chatom-poll__label">{option.label}</span>
              <span className="chatom-poll__count">
                {count(option.id)} (
                {total > 0 ? Math.round((count(option.id) / total) * 100) : 0}%)
              </span>
            </button>
          </li>
        ))}
      </ul>
      <p className="chatom-poll__total" aria-live="polite">
        {total} {total === 1 ? "vote" : "votes"}
      </p>
      {error && (
        <p className="chatom-poll__error" role="alert">
          vote failed
        </p>
      )}
    </div>
  );
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function normalizeSelection(value: unknown): string[] {
  return Array.isArray(value) ? value.filter((entry): entry is string => typeof entry === "string") : [];
}
