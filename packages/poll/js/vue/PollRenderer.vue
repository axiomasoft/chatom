<script setup lang="ts">
/**
 * `PollRenderer` — the `@axiomasoft/chatom/poll/vue` renderer for a `chatom.poll`
 * extension node. A THIN stateful renderer over the `@axiomasoft/chatom/vue` SDK: every bit
 * of transport/state/dedup machinery lives in `@axiomasoft/chatom`/`@axiomasoft/chatom/vue`
 * (`useExtensionAction` → `dispatchExtensionAction` → the store). Here we only
 * shape the poll UI and the vote interaction.
 *
 * CONTRACT (mirrors the poll backend, `packages/poll`):
 *   - POLL CONFIG (static) comes from the node `data` snapshot
 *     (`node.attrs.data`, also surfaced on the walker-merged `state`):
 *       `{ question: string, options: [{ id, label }], allowMultiselect: boolean }`
 *   - AGGREGATE STATE (live) comes from the resolved `nodes[]` companion via
 *     `useExtensionState(instanceId)` and the `extension.updated` broadcast:
 *       `{ tallies: { <optionId>: number }, totalVotes: number, closed?: true }`
 *     (the shared broadcast carries no per-viewer selection).
 *   - VOTE goes through `useExtensionAction(instanceId).act('vote', payload)`:
 *       single-select → `act('vote', optionId)`, multiselect → `act('vote', [ids])`.
 *     A closed poll does not send a vote. The REST response is `{ instanceId, tallies, totalVotes, closed, voted }` and
 *     `act()` resolves with that `data`; viewer_state.poll[instanceId].option_ids
 *     seeds the actor's selection on a fresh read or recovery.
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
import { computed, ref, watch } from "vue";
import type { ChatomExtensionNode } from "@axiomasoft/chatom";
import { useChatom, useSignal, useExtensionState, useExtensionAction } from "@axiomasoft/chatom/vue";

import type { PollOption } from "../generated/index.js";

const props = defineProps<{
  /** The extension node (carries `ext`, `instanceId`, `data` config snapshot, `fallbackText`). */
  node: ChatomExtensionNode;
  /**
   * The RESOLVED instance data the walker passes (resolved `nodes[]` aggregate
   * merged OVER the node snapshot). We read CONFIG from the node snapshot and the
   * live AGGREGATE from `useExtensionState`, but tolerate either appearing here too.
   */
  state?: Record<string, unknown> | undefined;
  /** The action target's channel id — threaded by ChatomContent. */
  channelId?: string | undefined;
  /** The action target's message id — threaded by ChatomContent. */
  messageId?: string | undefined;
  /** This instance's id — threaded by ChatomContent; mirrors `node.attrs.instanceId`. */
  instanceId?: string | undefined;
}>();

const instanceId = computed(
  () => props.instanceId ?? props.node.attrs.instanceId,
);

// The poll CONFIG snapshot — static across the instance's life. Prefer the node
// snapshot (config never changes); fall back to walker-passed `state` for robustness.
const config = computed<Record<string, unknown>>(
  () => (props.node.attrs as { data?: Record<string, unknown> } | undefined)?.data ?? {},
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

// The live AGGREGATE — resolved `nodes[]` data (reactive; picks up the
// `extension.updated` broadcast). Falls back to the walker-passed `state`, then the
// node snapshot, so a poll with a seeded aggregate renders before any vote.
const resolved = useExtensionState(instanceId.value);
const aggregate = computed<Record<string, unknown>>(
  () => resolved.value ?? props.state ?? props.node.attrs.data,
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

/** Action `close` stores this on the aggregate. Absence means the poll is still open. */
const closed = computed<boolean>(() => aggregate.value.closed === true);

/** The bar fill percentage (0–100) for an option, guarding a zero total. */
function percentOf(optionId: string): number {
  const total = totalVotes.value;
  if (total <= 0) {
    return 0;
  }
  return Math.round((tallyOf(optionId) / total) * 100);
}

// Own selections come from the viewer projection; broadcasts remain shared aggregates.
const votedIds = ref<readonly string[]>([]);
const snapshot = useSignal(useChatom().store.state);
const selection = computed(() => {
  const poll = snapshot.value.messages[props.channelId ?? ""]?.[props.messageId ?? ""]?.viewer_state?.poll;
  const overlay = isRecord(poll) ? poll[instanceId.value] : undefined;
  return isRecord(overlay) ? overlay.option_ids : undefined;
});
watch([() => props.channelId, () => props.messageId, instanceId, selection], () => {
  votedIds.value = normalizeVoted(selection.value);
}, { immediate: true });

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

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
  if (pending.value || closed.value || instanceId.value === "") {
    return;
  }
  const previous = votedIds.value;
  const next = nextSelection(optionId);
  // Optimistically reflect the selection locally so the highlight + bars move at once.
  votedIds.value = next;

  // Multiselect toggles each posted id. Send only the clicked option, not the whole set.
  const value: string | string[] = allowMultiselect.value ? [optionId] : optionId;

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
  return `${option.label}: ${String(count)} ${noun} (${String(percentOf(option.id))}%)`;
}

const totalLabel = computed<string>(() => {
  const total = totalVotes.value;
  return `${String(total)} ${total === 1 ? "vote" : "votes"}`;
});
</script>

<template>
  <div
    class="chatom-poll"
    :data-ext="node.attrs?.ext"
    role="group"
    :aria-label="question || 'Poll'"
  >
    <p
      v-if="question"
      class="chatom-poll__question"
    >
      {{ question }}
    </p>
    <p
      v-if="closed"
      class="chatom-poll__closed"
      data-testid="poll-closed"
    >
      Closed
    </p>

    <ul
      class="chatom-poll__options"
      role="list"
    >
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
          :disabled="pending || closed"
          @click="vote(option.id)"
        >
          <span
            class="chatom-poll__mark"
            aria-hidden="true"
          />
          <span
            class="chatom-poll__bar"
            aria-hidden="true"
          >
            <span
              class="chatom-poll__bar-fill"
              :style="{ width: `${percentOf(option.id)}%` }"
            />
          </span>
          <span class="chatom-poll__label">{{ option.label }}</span>
          <span
            class="chatom-poll__count"
            data-testid="poll-count"
          >
            {{ tallyOf(option.id) }} ({{ percentOf(option.id) }}%)
          </span>
        </button>
      </li>
    </ul>

    <p
      class="chatom-poll__total"
      data-testid="poll-total"
      aria-live="polite"
    >
      {{ totalLabel }}
    </p>
    <p
      v-if="error"
      class="chatom-poll__error"
      role="alert"
    >
      vote failed
    </p>
  </div>
</template>

<style src="../style.css"></style>
