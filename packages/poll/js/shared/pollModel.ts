/** Pure poll model, ballot selection, and optimistic tally helpers shared by Vue and React. */

import type { ChatomExtensionNode } from "@axiomasoft/chatom";
import type { PollOption } from "../generated/index.js";

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

/** Normalize a `chatom.poll` node's config and live aggregate into a defensive render model. */
export function resolvePollModel(
  node: ChatomExtensionNode,
  state: Record<string, unknown> | undefined,
  liveAggregate: Record<string, unknown> | undefined,
): {
  question: string;
  options: PollOption[];
  allowMultiselect: boolean;
  tallies: Record<string, number>;
  totalVotes: number;
  closed: boolean;
} {
  const nodeData = (node.attrs as { data?: Record<string, unknown> } | undefined)?.data ?? {};
  const config: Record<string, unknown> = state ? { ...nodeData, ...state } : nodeData;
  const aggregate = liveAggregate ?? state ?? nodeData;
  const options: PollOption[] = Array.isArray(config.options)
    ? config.options
        .filter((e): e is Record<string, unknown> & { id: string } => isRecord(e) && typeof e.id === "string" && e.id.length > 0)
        .map((e) => ({ id: e.id, label: typeof e.label === "string" ? e.label : e.id }))
    : [];
  const tallies: Record<string, number> = {};
  if (isRecord(aggregate.tallies)) {
    for (const [key, value] of Object.entries(aggregate.tallies)) {
      if (typeof value === "number" && Number.isFinite(value)) tallies[key] = value;
    }
  }
  const totalVotes =
    typeof aggregate.totalVotes === "number" && Number.isFinite(aggregate.totalVotes)
      ? aggregate.totalVotes
      : Object.values(tallies).reduce((sum, n) => sum + n, 0);
  return {
    question: typeof config.question === "string" ? config.question : "",
    options,
    allowMultiselect: config.allowMultiselect === true,
    tallies,
    totalVotes,
    closed: aggregate.closed === true,
  };
}

/** Bar fill percentage (0–100) for an option, guarding a zero total. */
export function pollPercent(count: number, totalVotes: number): number {
  return totalVotes > 0 ? Math.round((count / totalVotes) * 100) : 0;
}

/** Extract the viewer's persisted `option_ids` for `instanceId` from `viewer_state`. */
export function extractViewerPollOptionIds(
  viewerState: Record<string, unknown> | null | undefined,
  instanceId: string,
): unknown {
  const poll = isRecord(viewerState) ? viewerState.poll : undefined;
  const overlay = isRecord(poll) ? poll[instanceId] : undefined;
  return isRecord(overlay) ? overlay.option_ids : undefined;
}

/** Normalize a REST `voted` or viewer-state `option_ids` value into an id array. */
export function normalizePollVoted(voted: unknown): string[] {
  return typeof voted === "string"
    ? [voted]
    : Array.isArray(voted)
      ? voted.filter((entry): entry is string => typeof entry === "string")
      : [];
}

/** Compute the next local selection for an option toggle. */
export function nextPollSelection(
  current: readonly string[],
  optionId: string,
  allowMultiselect: boolean,
): string[] {
  if (!allowMultiselect) return [optionId];
  return current.includes(optionId) ? current.filter((id) => id !== optionId) : [...current, optionId];
}

/** Optimistically reconcile tallies for a local selection change. */
export function optimisticPollTallies(
  current: Record<string, unknown>,
  previous: readonly string[],
  next: readonly string[],
): Record<string, unknown> {
  const baseTallies: Record<string, number> = isRecord(current.tallies)
    ? { ...(current.tallies as Record<string, number>) }
    : {};
  const baseTotal = typeof current.totalVotes === "number" ? current.totalVotes : 0;
  const added = next.filter((id) => !previous.includes(id));
  const removed = previous.filter((id) => !next.includes(id));
  for (const id of added) baseTallies[id] = (baseTallies[id] ?? 0) + 1;
  for (const id of removed) baseTallies[id] = Math.max(0, (baseTallies[id] ?? 0) - 1);
  return { ...current, tallies: baseTallies, totalVotes: Math.max(0, baseTotal + added.length - removed.length) };
}
