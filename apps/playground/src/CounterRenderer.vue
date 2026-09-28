<script setup lang="ts">
/**
 * Playground-only stateful extension renderer for `test.counter` (Slice 6b demo).
 *
 * NOT shipped in `@axiomasoft/chatom/vue` — it lives in the playground/mock layer purely to
 * prove the interactive round-trip VISUALLY before the real poll renderer lands
 * in Slice 7. It reads the resolved instance state via `useExtensionState`
 * (Slice 5) and drives an "increment" action via `useExtensionAction` (Slice 6b):
 * optimistic flip → POST → reconcile, with the actor's own `extension.updated`
 * echo deduped by idempotency key.
 *
 * Slice 7b — message context is now THREADED by the `ChatomContent` walker: this
 * renderer receives `channelId`/`messageId`/`instanceId` as props (and they are
 * equally available via `injectMessageContext()`), so it dispatches the action
 * through the one-arg `useExtensionAction(instanceId)` form with NO host shim. The
 * old playground-only `counterContext` provide/inject is gone.
 *
 * Registered with `provideExtensions({ 'test.counter': CounterRenderer })` in the
 * playground only.
 */
import { computed } from "vue";
import type { ChatomExtensionNode } from "@axiomasoft/chatom";
import { useExtensionState, useExtensionAction } from "@axiomasoft/chatom/vue";

const props = defineProps<{
  /** The extension node (carries `ext`, `instanceId`, `data` snapshot, `fallbackText`). */
  node: ChatomExtensionNode;
  /** The RESOLVED instance data the walker passes (resolved state over snapshot). */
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

// Threaded form: the channel/message ids come from the injected message context
// (the same ids passed as props), so the renderer needs no host shim.
const { act, pending, error } = useExtensionAction(instanceId.value);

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
  gap: var(--chatom-spacing-2, 0.5rem);
  padding: var(--chatom-spacing-2, 0.5rem) var(--chatom-spacing-3, 0.75rem);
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
