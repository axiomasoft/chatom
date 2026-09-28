<script setup lang="ts">
/**
 * `PollRenderer` (Slice 7c) — the `@axiomasoft/chatom-poll/vue` renderer for a `chatom.poll`
 * extension node. A THIN stateful renderer over the `@axiomasoft/chatom/vue` SDK: every bit
 * of transport/state/dedup machinery lives in `@axiomasoft/chatom`/`@axiomasoft/chatom/vue`
 * (`useExtensionAction` → `dispatchExtensionAction` → the store). Here we only
 * shape the poll UI and the vote interaction.
 *
 * CONTRACT (mirrors the poll backend, `packages/poll`):
 *   - POLL CONFIG (static) comes from the node `data` snapshot
 *     (`node.attrs.data`, also surfaced on the walker-merged `state`):
 *       `{ question: string, options: [{ id, label }], allowMultiselect: boolean }`
 *   - AGGREGATE STATE (live) comes from the resolved `extensions[]` companion via
 *     `useExtensionState(instanceId)` and the `extension.updated` broadcast:
 *       `{ tallies: { <optionId>: number }, totalVotes: number }`  (NO per-viewer
 *     `voted` on the broadcast/read — that is a documented backend limitation).
 *   - VOTE goes through `useExtensionAction(instanceId).act('vote', payload)`:
 *       single-select → `act('vote', optionId)`, multiselect → `act('vote', [ids])`.
 *     The REST response is `{ instanceId, tallies, totalVotes, voted }` and
 *     `act()` resolves with that `data`; `voted` is the ACTOR's OWN vote, known
 *     only AFTER they vote this session — we hold it in local `votedIds` for the
 *     session (the fresh read carries no `voted`).
 *
 * INTERACTION: click an option → OPTIMISTIC tally bump (and local `votedIds`
 * update) so the bar moves instantly → POST → reconcile from the projected
 * `{ tallies, totalVotes, voted }`. OTHER actors' votes arrive over
 * `extension.updated` and move the tallies live (own-echo dedup already handled by
 * `@axiomasoft/chatom`). Controls are disabled while a vote is `pending`.
 *
 * SAFETY: text interpolation only — no `v-html`. Theme strictly via `--chatom-*`
 * tokens. Never throws on a malformed/missing `data`: a poll with no question or
 * no options degrades to an empty, inert card.
 */
import { computed, ref } from "vue";
import type { ChatomExtensionNode } from "@axiomasoft/chatom";
import { useExtensionState, useExtensionAction } from "@axiomasoft/chatom/vue";

interface PollOption {
  id: string;
  label: string;
}

const props = defineProps<{
  /** The extension node (carries `ext`, `instanceId`, `data` config snapshot, `fallbackText`). */
  node: ChatomExtensionNode;
  /**
   * The RESOLVED instance data the walker passes (resolved `extensions[]` aggregate
   * merged OVER the node snapshot). We read CONFIG from the node snapshot and the
   * live AGGREGATE from `useExtensionState`, but tolerate either appearing here too.
   */
  state?: Record<string, unknown> | undefined;
  /** The action target's channel id — threaded by ChatomContent (Slice 7b). */
  channelId?: string | undefined;
  /** The action target's message id — threaded by ChatomContent (Slice 7b). */
  messageId?: string | undefined;
  /** This instance's id — threaded by ChatomContent; mirrors `node.attrs.instanceId`. */
  instanceId?: string | undefined;
}>();

const instanceId = computed(
  () => props.instanceId ?? props.node.attrs?.instanceId ?? "",
);

// The poll CONFIG snapshot — static across the instance's life. Prefer the node
// snapshot (config never changes); fall back to walker-passed `state` for robustness.
const config = computed<Record<string, unknown>>(
  () => props.node.attrs?.data ?? props.state ?? {},
);

/** The poll question, or `""` when absent (renders an empty heading, never blank-crashes). */
const question = computed<string>(() => {
  const value = config.value.question;
  return typeof value === "string" ? value : "";
});

/** Whether more than one option may be selected (checkbox vs radio). */
const allowMultiselect = computed<boolean>(
  () => config.value.allowMultiselect === true,
);

/**
 * The poll options as `{ id, label }`, defensively normalized: only entries with a
 * non-empty string `id` survive (a malformed entry is skipped, never throws). A
 * missing/non-array `options` yields `[]` — an inert poll.
 */
const options = computed<PollOption[]>(() => {
  const raw = config.value.options;
  if (!Array.isArray(raw)) {
    return [];
  }
  const result: PollOption[] = [];
  for (const entry of raw) {
    if (entry === null || typeof entry !== "object") {
      continue;
    }
    const id = (entry as { id?: unknown }).id;
    if (typeof id !== "string" || id.length === 0) {
      continue;
    }
    const label = (entry as { label?: unknown }).label;
    result.push({ id, label: typeof label === "string" ? label : id });
  }
  return result;
});

// The live AGGREGATE — resolved `extensions[]` data (reactive; picks up the
// `extension.updated` broadcast). Falls back to the walker-passed `state`, then the
// node snapshot, so a poll with a seeded aggregate renders before any vote.
const resolved = useExtensionState(instanceId.value);
const aggregate = computed<Record<string, unknown>>(
  () => resolved.value ?? props.state ?? props.node.attrs?.data ?? {},
);

/** The per-option vote counts, keyed by option id (`{}` when absent). */
const tallies = computed<Record<string, number>>(() => {
  const raw = aggregate.value.tallies;
  if (raw === null || typeof raw !== "object") {
    return {};
  }
  const result: Record<string, number> = {};
  for (const [key, value] of Object.entries(raw as Record<string, unknown>)) {
    if (typeof value === "number" && Number.isFinite(value)) {
      result[key] = value;
    }
  }
  return result;
});

/** Total votes — prefer the explicit aggregate, else the sum of tallies. */
const totalVotes = computed<number>(() => {
  const explicit = aggregate.value.totalVotes;
  if (typeof explicit === "number" && Number.isFinite(explicit)) {
    return explicit;
  }
  return Object.values(tallies.value).reduce((sum, n) => sum + n, 0);
});

function tallyOf(optionId: string): number {
  return tallies.value[optionId] ?? 0;
}

/** The bar fill percentage (0–100) for an option, guarding a zero total. */
function percentOf(optionId: string): number {
  const total = totalVotes.value;
  if (total <= 0) {
    return 0;
  }
  return Math.round((tallyOf(optionId) / total) * 100);
}

// The ACTOR's OWN vote, held for THIS SESSION only — the fresh read/broadcast
// carries no per-viewer `voted`, so we learn it solely from the REST response.
const votedIds = ref<readonly string[]>([]);

function hasVoted(optionId: string): boolean {
  return votedIds.value.includes(optionId);
}

/** Normalize the REST `voted` (null | string | string[]) into an id array. */
function normalizeVoted(voted: unknown): string[] {
  if (typeof voted === "string") {
    return [voted];
  }
  if (Array.isArray(voted)) {
    return voted.filter((v): v is string => typeof v === "string");
  }
  return [];
}

// Threaded form: the channel/message ids come from the injected message context
// (the same ids passed as props), so the renderer needs no host shim.
const { act, pending, error } = useExtensionAction(instanceId.value);

/**
 * Compute the next local selection for an option toggle: single-select replaces
 * the choice; multiselect toggles the option in/out of the set.
 */
function nextSelection(optionId: string): string[] {
  if (!allowMultiselect.value) {
    return [optionId];
  }
  const current = votedIds.value;
  return current.includes(optionId)
    ? current.filter((id) => id !== optionId)
    : [...current, optionId];
}

/**
 * Optimistically reconcile the tallies for a selection change so the bars move
 * instantly: increment newly-selected options, decrement deselected ones (vs the
 * previous local `votedIds`), clamped at zero. `totalVotes` follows the net delta.
 */
function optimisticTallies(
  current: Record<string, unknown>,
  previous: readonly string[],
  next: readonly string[],
): Record<string, unknown> {
  const baseTallies =
    current.tallies !== null && typeof current.tallies === "object"
      ? { ...(current.tallies as Record<string, number>) }
      : {};
  const baseTotal =
    typeof current.totalVotes === "number" ? current.totalVotes : 0;

  const added = next.filter((id) => !previous.includes(id));
  const removed = previous.filter((id) => !next.includes(id));

  for (const id of added) {
    baseTallies[id] = (baseTallies[id] ?? 0) + 1;
  }
  for (const id of removed) {
    baseTallies[id] = Math.max(0, (baseTallies[id] ?? 0) - 1);
  }
  const total = Math.max(0, baseTotal + added.length - removed.length);
  return { ...current, tallies: baseTallies, totalVotes: total };
}

async function vote(optionId: string): Promise<void> {
  if (pending.value || instanceId.value === "") {
    return;
  }
  const previous = votedIds.value;
  const next = nextSelection(optionId);
  // Optimistically reflect the selection locally so the highlight + bars move at once.
  votedIds.value = next;

  // The wire `value` shape: single id (single-select) or an id array (multiselect).
  const value: string | string[] = allowMultiselect.value ? next : optionId;

  try {
    const data = await act("vote", value, (cur) =>
      optimisticTallies(cur, previous, next),
    );
    // Reconcile the actor's OWN `voted` from the projected REST response. The
    // tallies/totalVotes already reconcile through the store (resolved state).
    if ("voted" in data) {
      votedIds.value = normalizeVoted(data.voted);
    }
  } catch {
    // The composable reverts the optimistic store change + sets `error`; restore
    // the local selection too so the highlight matches the reverted aggregate.
    votedIds.value = previous;
  }
}

/** A11y label for an option: "<label>: <count> votes (<percent>%)". */
function ariaLabelFor(option: PollOption): string {
  const count = tallyOf(option.id);
  const noun = count === 1 ? "vote" : "votes";
  return `${option.label}: ${count} ${noun} (${percentOf(option.id)}%)`;
}

const totalLabel = computed<string>(() => {
  const total = totalVotes.value;
  return `${total} ${total === 1 ? "vote" : "votes"}`;
});
</script>

<template>
  <div
    class="chatom-poll"
    :data-ext="node.attrs?.ext"
    role="group"
    :aria-label="question || 'Poll'"
  >
    <p v-if="question" class="chatom-poll__question">{{ question }}</p>

    <ul class="chatom-poll__options" role="list">
      <li
        v-for="option in options"
        :key="option.id"
        class="chatom-poll__option"
        :class="{ 'chatom-poll__option--voted': hasVoted(option.id) }"
      >
        <button
          type="button"
          class="chatom-poll__control"
          :class="{ 'chatom-poll__control--multi': allowMultiselect }"
          :role="allowMultiselect ? 'checkbox' : 'radio'"
          :aria-checked="hasVoted(option.id)"
          :aria-label="ariaLabelFor(option)"
          :data-testid="`poll-option-${option.id}`"
          :data-option-id="option.id"
          :disabled="pending"
          @click="vote(option.id)"
        >
          <span class="chatom-poll__mark" aria-hidden="true"></span>
          <span class="chatom-poll__bar" aria-hidden="true">
            <span
              class="chatom-poll__bar-fill"
              :style="{ width: `${percentOf(option.id)}%` }"
            ></span>
          </span>
          <span class="chatom-poll__label">{{ option.label }}</span>
          <span class="chatom-poll__count" data-testid="poll-count">
            {{ tallyOf(option.id) }} ({{ percentOf(option.id) }}%)
          </span>
        </button>
      </li>
    </ul>

    <p class="chatom-poll__total" data-testid="poll-total" aria-live="polite">
      {{ totalLabel }}
    </p>
    <p v-if="error" class="chatom-poll__error" role="alert">vote failed</p>
  </div>
</template>

<style>
.chatom-poll {
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-2, 0.5rem);
  padding: var(--chatom-spacing-3, 0.75rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-md, 8px);
  background: var(--chatom-color-surface, #fff);
  color: var(--chatom-color-text, #111);
  max-inline-size: 28rem;
}

.chatom-poll__question {
  margin: 0;
  font-weight: var(--chatom-font-weight-semibold, 600);
}

.chatom-poll__options {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--chatom-spacing-2, 0.5rem);
}

.chatom-poll__option {
  margin: 0;
}

.chatom-poll__control {
  position: relative;
  display: grid;
  grid-template-columns: auto 1fr auto;
  align-items: center;
  gap: var(--chatom-spacing-2, 0.5rem);
  inline-size: 100%;
  padding: var(--chatom-spacing-2, 0.5rem) var(--chatom-spacing-3, 0.75rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 4px);
  background: var(--chatom-color-surface, #fff);
  color: inherit;
  font: inherit;
  text-align: start;
  cursor: pointer;
}

.chatom-poll__control:hover:not(:disabled) {
  background: var(--chatom-color-surface-hover, #f3f4f6);
}

.chatom-poll__control:disabled {
  opacity: 0.7;
  cursor: progress;
}

.chatom-poll__control:focus-visible {
  outline: 2px solid var(--chatom-color-primary, #2563eb);
  outline-offset: 2px;
}

/* The selection indicator: a circle for radio, a square for checkbox. */
.chatom-poll__mark {
  inline-size: 1rem;
  block-size: 1rem;
  border: 2px solid var(--chatom-color-border, #ccc);
  border-radius: 50%;
}

.chatom-poll__control--multi .chatom-poll__mark {
  border-radius: var(--chatom-radius-sm, 4px);
}

.chatom-poll__option--voted .chatom-poll__mark {
  border-color: var(--chatom-color-primary, #2563eb);
  background: var(--chatom-color-primary, #2563eb);
  box-shadow: inset 0 0 0 2px var(--chatom-color-surface, #fff);
}

.chatom-poll__option--voted .chatom-poll__control {
  border-color: var(--chatom-color-primary, #2563eb);
}

/* The tally bar sits behind the label as a track + fill. */
.chatom-poll__bar {
  position: relative;
  block-size: 0.5rem;
  border-radius: var(--chatom-radius-pill, 999px);
  background: var(--chatom-color-surface-sunken, #e5e7eb);
  overflow: hidden;
}

.chatom-poll__bar-fill {
  position: absolute;
  inset-block: 0;
  inset-inline-start: 0;
  background: var(--chatom-color-primary, #2563eb);
  transition: width 0.2s ease;
}

.chatom-poll__label {
  grid-column: 2;
  grid-row: 1;
  align-self: end;
  font-size: var(--chatom-font-size-sm, 0.875rem);
}

.chatom-poll__bar {
  grid-column: 2;
  grid-row: 2;
}

.chatom-poll__count {
  grid-column: 3;
  grid-row: 1 / span 2;
  color: var(--chatom-color-text-muted, #666);
  font-size: var(--chatom-font-size-xs, 0.75rem);
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.chatom-poll__total {
  margin: 0;
  color: var(--chatom-color-text-muted, #666);
  font-size: var(--chatom-font-size-xs, 0.75rem);
}

.chatom-poll__error {
  margin: 0;
  color: var(--chatom-color-danger, #dc2626);
  font-size: var(--chatom-font-size-xs, 0.75rem);
}
</style>
