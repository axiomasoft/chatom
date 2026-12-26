import { useCallback, useMemo, useRef, useState, type ReactNode } from "react";
import { useChatom, useSelector, type NodeProps } from "@axiomasoft/chatom/react";
import { extractViewerPollOptionIds, nextPollSelection, normalizePollVoted, pollPercent, resolvePollModel } from "../shared/pollModel.js";
import "./style.css";

/** Votes use the existing channel action API; the host owns refreshed state. */
export function PollRenderer({ node, state, channelId, messageId, instanceId }: NodeProps): ReactNode {
  const chat = useChatom();
  const { question, options, allowMultiselect, tallies, totalVotes: total, closed } = resolvePollModel(node, state, undefined);
  const count = (id: string) => tallies[id] ?? 0;
  const id = instanceId ?? node.attrs.instanceId;
  const selection = useSelector(chat.store.state, useCallback((snapshot) =>
    extractViewerPollOptionIds(snapshot.messages[channelId ?? ""]?.[messageId ?? ""]?.viewer_state, id),
  [channelId, messageId, id]));
  const scope = useMemo(() => ({ chat, channelId, messageId, id, selection }), [chat, channelId, messageId, id, selection]);
  const [local, setLocal] = useState<{ scope: typeof scope; ids: string[] } | null>(null);
  const voted = local?.scope === scope ? local.ids : normalizePollVoted(selection);
  const [pending, setPending] = useState(false);
  const [error, setError] = useState(false);
  const inFlight = useRef(false);
  async function vote(optionId: string): Promise<void> {
    if (inFlight.current || closed || !channelId || !messageId || !id) return;
    inFlight.current = true;
    setPending(true);
    setError(false);
    const next = nextPollSelection(voted, optionId, allowMultiselect);
    try {
      const { voted: response } = await chat.channel(channelId).extensionAction(messageId, id, {
        actionId: "vote",
        value: allowMultiselect ? [optionId] : optionId,
      }).result;
      setLocal({ scope, ids: typeof response === "string" || Array.isArray(response) ? normalizePollVoted(response) : next });
    } catch {
      setError(true);
    } finally {
      inFlight.current = false;
      setPending(false);
    }
  }
  return (
    <div className="chatom-poll" data-ext={node.attrs.ext} role="group" aria-label={question || "Poll"}>
      {question && <p className="chatom-poll__question">{question}</p>}
      {closed && <p className="chatom-poll__closed" data-testid="poll-closed">Closed</p>}
      <ul className="chatom-poll__options">
        {options.map((option) => (
          <li key={option.id} className={`chatom-poll__option${voted.includes(option.id) ? " chatom-poll__option--voted" : ""}`}>
            <button
              type="button"
              className="chatom-poll__control"
              role={allowMultiselect ? "checkbox" : "radio"}
              aria-checked={voted.includes(option.id)}
              disabled={pending || closed || !channelId || !messageId || !id}
              onClick={() => void vote(option.id)}
            >
              <span className="chatom-poll__label">{option.label}</span>
              <span className="chatom-poll__count">{count(option.id)} ({pollPercent(count(option.id), total)}%)</span>
            </button>
          </li>
        ))}
      </ul>
      <p className="chatom-poll__total" aria-live="polite">{total} {total === 1 ? "vote" : "votes"}</p>
      {error && <p className="chatom-poll__error" role="alert">vote failed</p>}
    </div>
  );
}
