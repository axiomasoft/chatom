/**
 * `useExtensionAction` (Slice 6b, plan §B) — the interactive action dispatcher
 * for one stateful extension instance.
 *
 * Thin wrapper over `ChannelHandle.extensionAction` (the optimistic apply, the
 * POST, the projected-state reconcile, the own-echo dedup and the revert all
 * live in `@chatom/client`). Here we only track a `pending` flag and surface the
 * last error, and `await` the dispatch's `result` so an `act()` caller can react
 * to the settled projected state (or a rejection).
 *
 * Pairs with Slice-5's `useExtensionState(instanceId)`: a stateful renderer reads
 * the resolved `data` from `useExtensionState` and drives changes through `act`.
 *
 * @example
 *   const state = useExtensionState("poll-1");
 *   const { act, pending } = useExtensionAction(channelId, messageId, "poll-1");
 *   // vote: optimistic flip → POST → reconcile
 *   await act("vote", { optionId: "a" }, (cur) => ({ ...cur, voted: "a" }));
 */

import { readonly, ref, toValue, type MaybeRefOrGetter, type Ref } from "vue";
import type { ChannelId, MessageId } from "@chatom/client";
import { useChatom } from "./useChatom.js";

/** An optimistic reducer: current resolved `data` → the next `data` to show. */
export type ExtensionOptimistic = (
  current: Record<string, unknown>,
) => Record<string, unknown>;

/** What {@link useExtensionAction} returns. */
export interface UseExtensionAction {
  /** True while an action REST round-trip is in flight. */
  pending: Readonly<Ref<boolean>>;
  /** The error from the most recent action, if it failed (else `null`). */
  error: Readonly<Ref<unknown>>;
  /**
   * Dispatch an action on the instance. Applies `optimistic` to the instance's
   * resolved `data` immediately (when given), POSTs `actionId`/`value`, reconciles
   * from the actor's projected state and reverts on failure. Resolves with the
   * projected `data`.
   */
  act(
    actionId: string,
    value?: unknown,
    optimistic?: ExtensionOptimistic,
  ): Promise<Record<string, unknown>>;
}

export function useExtensionAction(
  channelId: MaybeRefOrGetter<ChannelId>,
  messageId: MaybeRefOrGetter<MessageId>,
  instanceId: MaybeRefOrGetter<string>,
): UseExtensionAction {
  const chat = useChatom();
  const pending = ref(false);
  const error = ref<unknown>(null);

  async function act(
    actionId: string,
    value?: unknown,
    optimistic?: ExtensionOptimistic,
  ): Promise<Record<string, unknown>> {
    pending.value = true;
    error.value = null;
    try {
      const dispatch = chat
        .channel(toValue(channelId))
        .extensionAction(toValue(messageId), toValue(instanceId), {
          actionId,
          ...(value !== undefined ? { value } : {}),
          ...(optimistic !== undefined ? { optimistic } : {}),
        });
      return await dispatch.result;
    } catch (err: unknown) {
      error.value = err;
      throw err;
    } finally {
      pending.value = false;
    }
  }

  return {
    pending: readonly(pending),
    error: readonly(error) as Readonly<Ref<unknown>>,
    act,
  };
}
