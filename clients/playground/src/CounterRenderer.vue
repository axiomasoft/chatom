<script setup lang="ts">
/**
 * Playground-only stateful extension renderer for `test.counter` (Slice 6b demo).
 *
 * NOT shipped in `@chatom/vue` — it lives in the playground/mock layer purely to
 * prove the interactive round-trip VISUALLY before the real poll renderer lands
 * in Slice 7. It reads the resolved instance state via `useExtensionState`
 * (Slice 5) and drives an "increment" action via `useExtensionAction` (Slice 6b):
 * optimistic flip → POST → reconcile, with the actor's own `extension.updated`
 * echo deduped by idempotency key.
 *
 * Registered with `provideExtensions({ 'test.counter': CounterRenderer })` in the
 * playground only.
 */
import { computed, inject } from "vue";
import type { ChatomExtensionNode } from "@chatom/client";
import { useExtensionState, useExtensionAction } from "@chatom/vue";
import { counterContextKey } from "./counterContext.js";

const props = defineProps<{
  /** The extension node (carries `ext`, `instanceId`, `data` snapshot, `fallbackText`). */
  node: ChatomExtensionNode;
  /** The RESOLVED instance data the walker passes (resolved state over snapshot). */
  state?: Record<string, unknown> | undefined;
}>();

const instanceId = computed(() => props.node.attrs?.instanceId ?? "");

// The walker does not thread message context to extension renderers (it stays
// kind-agnostic), so the playground host provides channel/message ids via inject.
const context = inject(counterContextKey, { channelId: "", messageId: "" });

// Resolved state (reactive) — falls back to the node snapshot when no entry.
const resolved = useExtensionState(instanceId.value);

/** The current count: resolved → walker-passed state → node snapshot → 0. */
const count = computed<number>(() => {
  const data = resolved.value ?? props.state ?? props.node.attrs?.data ?? {};
  const value = (data as { count?: unknown }).count;
  return typeof value === "number" ? value : 0;
});

const label = computed<string>(() => {
  const data = resolved.value ?? props.state ?? props.node.attrs?.data ?? {};
  const name = (data as { label?: unknown }).label;
  return typeof name === "string" ? name : "Counter";
});

const { act, pending, error } = useExtensionAction(
  () => context.channelId,
  () => context.messageId,
  instanceId.value,
);

async function increment(): Promise<void> {
  try {
    // Optimistic bump: +1 on the resolved data so the UI moves instantly; the
    // mock POST returns the actor's projected state, then an actor-tagged echo
    // arrives (deduped by idempotency key) — proving zero double-apply.
    await act("increment", 1, (cur) => ({
      ...cur,
      count: (typeof cur.count === "number" ? cur.count : 0) + 1,
    }));
  } catch {
    // error ref already set by the composable; swallow so the demo never throws.
  }
}
</script>

<template>
  <div class="counter-ext" :data-ext="node.attrs?.ext">
    <span class="counter-ext__label">{{ label }}</span>
    <strong class="counter-ext__count" data-testid="counter-value">{{ count }}</strong>
    <button
      type="button"
      class="counter-ext__btn"
      data-testid="counter-increment"
      :disabled="pending"
      @click="increment"
    >
      {{ pending ? "…" : "+1" }}
    </button>
    <span v-if="error" class="counter-ext__error">action failed</span>
  </div>
</template>

<style>
.counter-ext {
  display: inline-flex;
  align-items: center;
  gap: var(--chatom-space-2, 0.5rem);
  padding: var(--chatom-space-2, 0.5rem) var(--chatom-space-3, 0.75rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-md, 8px);
  background: var(--chatom-color-surface, #fff);
}

.counter-ext__count {
  min-inline-size: 1.5rem;
  text-align: center;
  font-variant-numeric: tabular-nums;
}

.counter-ext__btn {
  padding: 0.15rem 0.6rem;
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-sm, 4px);
  background: var(--chatom-color-primary, #2563eb);
  color: var(--chatom-color-on-primary, #fff);
  font: inherit;
  cursor: pointer;
}

.counter-ext__btn:disabled {
  opacity: 0.6;
  cursor: progress;
}

.counter-ext__error {
  color: var(--chatom-color-danger, #dc2626);
  font-size: var(--chatom-font-size-xs, 0.75rem);
}
</style>
