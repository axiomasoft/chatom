/**
 * `useExtensionAction` (Slice 6b, plan §B) — the interactive action dispatcher
 * for one stateful extension instance.
 *
 * Thin wrapper over `ChannelHandle.extensionAction` (the optimistic apply, the
 * POST, the projected-state reconcile, the own-echo dedup and the revert all
 * live in `@axiomasoft/chatom`). Here we only track a `pending` flag and surface the
 * last error, and `await` the dispatch's `result` so an `act()` caller can react
 * to the settled projected state (or a rejection).
 *
 * Pairs with Slice-5's `useExtensionState(instanceId)`: a stateful renderer reads
 * the resolved `data` from `useExtensionState` and drives changes through `act`.
 *
 * Slice 7b — two call forms:
 *  - EXPLICIT (back-compat): pass `(channelId, messageId, instanceId)` when the
 *    host wires the ids itself.
 *  - THREADED: pass only `(instanceId)` inside an extension renderer rendered by
 *    `<ChatomContent :channel-id :message-id>` — the channel/message ids come from
 *    `injectMessageContext()`, so the renderer needs no host shim.
 *
 * @example
 *   // explicit
 *   const { act, pending } = useExtensionAction(channelId, messageId, "poll-1");
 *   // threaded (inside an extension renderer under ChatomContent)
 *   const { act } = useExtensionAction("poll-1");
 *   await act("vote", { optionId: "a" }, (cur) => ({ ...cur, voted: "a" }));
 */

import { readonly, ref, toValue, type MaybeRefOrGetter, type Ref } from "vue";
import type { ChannelId, MessageId } from "@axiomasoft/chatom";
import { injectMessageContext } from "../content/nodes.js";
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
  act: (
    actionId: string,
    value?: unknown,
    optimistic?: ExtensionOptimistic,
  ) => Promise<Record<string, unknown>>;
}

/**
 * Threaded form — inside an extension renderer under
 * `<ChatomContent :channel-id :message-id>`, the channel/message ids come from
 * `injectMessageContext()`; only the `instanceId` is needed.
 */
export function useExtensionAction(
  instanceId: MaybeRefOrGetter<string>,
): UseExtensionAction;
/**
 * Explicit form (back-compat) — the host supplies all three ids.
 */
export function useExtensionAction(
  channelId: MaybeRefOrGetter<ChannelId>,
  messageId: MaybeRefOrGetter<MessageId>,
  instanceId: MaybeRefOrGetter<string>,
): UseExtensionAction;
export function useExtensionAction(
  channelIdOrInstanceId: MaybeRefOrGetter<string>,
  messageId?: MaybeRefOrGetter<MessageId>,
  instanceId?: MaybeRefOrGetter<string>,
): UseExtensionAction {
  const chat = useChatom();
  const pending = ref(false);
  const error = ref<unknown>(null);

  // One-arg threaded form vs three-arg explicit form. In the threaded form the
  // channel/message ids come from the injected message context (the ids
  // `<ChatomContent>` provided), so a renderer needs no host shim.
  const threaded = messageId === undefined || instanceId === undefined;
  const context = threaded ? injectMessageContext() : undefined;
  const resolvedChannelId: MaybeRefOrGetter<ChannelId> = threaded
    ? () => required(context).value.channelId
    : channelIdOrInstanceId;
  const resolvedMessageId: MaybeRefOrGetter<MessageId> = threaded
    ? () => required(context).value.messageId
    : messageId;
  const resolvedInstanceId: MaybeRefOrGetter<string> = threaded
    ? channelIdOrInstanceId
    : instanceId;

  async function act(
    actionId: string,
    value?: unknown,
    optimistic?: ExtensionOptimistic,
  ): Promise<Record<string, unknown>> {
    pending.value = true;
    error.value = null;
    try {
      const dispatch = chat
        .channel(toValue(resolvedChannelId))
        .extensionAction(toValue(resolvedMessageId), toValue(resolvedInstanceId), {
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
    error: readonly(error),
    act,
  };
}

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
