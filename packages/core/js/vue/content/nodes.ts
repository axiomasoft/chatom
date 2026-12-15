/**
 * Extension-renderer registry + resolved-state lookup.
 *
 * An `extension` node in a chatom document (`{type:"extension", attrs:{ext,
 * instanceId, version, data, fallbackText}}`) draws through a per-SLUG renderer
 * keyed by `attrs.ext` (e.g. `chatom.link-card`). This module formalizes the
 * registry of those renderers and the lookup of each instance's RESOLVED state.
 *
 * It is built on the EXACT mechanics of the node-renderer registry
 * (`./registry.ts`): a `Record<slug, Component>` carried down the tree via
 * provide/inject with a frozen shallow-merge on nest — deliberately mirrored so
 * the two seams behave identically. It is a SEPARATE, OPEN key-space from the
 * deliberately-CLOSED `useComponents` (base-component reskinning): `provideExtensions`
 * registers an open set of extension slugs.
 *
 * `<ChatomContent>` shallow-merges the provided extension registry (under the
 * defaults) into the node registry it consults, so the walker's existing
 * `attrs.ext` lookup picks up a per-slug renderer with no fork of the walker. An
 * unregistered slug still falls through to the base `extension` renderer
 * (`ExtensionFallbackNode`, which renders `fallbackText`) — never blank, never
 * throws.
 *
 * RESOLVED STATE: the server emits a `nodes[]` companion on each message
 * — one resolved instance per extension node, keyed by `instanceId`.
 * `useExtensionState(instanceId)` looks that list up and returns the resolved
 * `data`, FALLING BACK to the node's `attrs.data` snapshot when no resolved entry
 * exists (a render-only extension has no child state — it renders from the node
 * snapshot). The walker passes the same resolved data to each renderer as a prop;
 * resolved state OVERRIDES the node snapshot.
 */

import {
  computed,
  inject,
  provide,
  toValue,
  type Component,
  type ComputedRef,
  type InjectionKey,
  type MaybeRefOrGetter,
} from "vue";
import type { ChannelId, MessageExtension, MessageId } from "@axiomasoft/chatom";

/**
 * The extension-slug → component map. Keys are extension slugs (`vendor.kind`,
 * e.g. `chatom.link-card`); values are the renderer for that kind. The key-space
 * is intentionally OPEN — any registered slug may carry a renderer — unlike the
 * closed `ComponentOverrides`.
 */
export type ExtensionRegistry = Record<string, Component | undefined>;

/**
 * Reserved renderer keys of the core slots a module fills through `createChatom({ plugins })`:
 * the message row renders the files of a message (`FileReference[]`) through the first, the composer
 * wraps its row in the second. An unregistered slot renders nothing extra.
 */
export const FILE_LIST_SLOT = "chatom.attachments.files";
export const COMPOSER_FILES_SLOT = "chatom.attachments.input";

/** Injection key carrying the merged extension-renderer map down the tree. */
const extensionsKey: InjectionKey<Readonly<ExtensionRegistry>> = Symbol(
  "chatom:nodes",
);

/**
 * Injection key carrying the current message's resolved `nodes[]` down the
 * tree, so `useExtensionState` (and the walker) can resolve an instance's state
 * by `instanceId`. `<ChatomContent>` provides this from its `nodes` prop.
 */
const extensionStateKey: InjectionKey<
  ComputedRef<readonly MessageExtension[]>
> = Symbol("chatom:extension-state");

/**
 * The message a document is being rendered for. A STATEFUL extension
 * renderer needs `(channelId, messageId, instanceId)` to dispatch an action via
 * `useExtensionAction`; `instanceId` lives on the node, so this seam threads the
 * other two from the host message down to the renderer. Both are optional because
 * a standalone document (no owning message — e.g. a preview) may render without a
 * channel/message; a stateful renderer then has no action target (empty ids).
 */
export interface MessageContext {
  /** The channel the rendered message belongs to (`""` when unbound). */
  channelId: ChannelId;
  /** The message the rendered document belongs to (`""` when unbound). */
  messageId: MessageId;
}

/**
 * Injection key carrying the current {@link MessageContext} down the tree. Reactive
 * so the ids stay live if the host swaps them. `<ChatomContent>` provides this from
 * its `channelId`/`messageId` props.
 */
const messageContextKey: InjectionKey<ComputedRef<MessageContext>> = Symbol(
  "chatom:message-context",
);

/** The empty default registry — frozen and shared so `inject` is allocation-free. */
const EMPTY: Readonly<ExtensionRegistry> = Object.freeze({});

/** The empty default message context — frozen and shared so `inject` is cheap. */
const EMPTY_CONTEXT: MessageContext = Object.freeze({
  channelId: "",
  messageId: "",
});

/** The empty default extension-state list — frozen and shared. */
const EMPTY_STATE: readonly MessageExtension[] = Object.freeze([]);

/**
 * Provide extension renderers to the current subtree. Shallow-merges over any
 * registry provided by an ancestor (and over the base defaults installed by
 * `<ChatomContent>`), so nested providers compose: inner keys win, outer keys are
 * inherited — the EXACT mechanics of `provideNodes`. Call inside a component's
 * `setup()`. Pass only the slugs you want to register/replace; everything else
 * falls back to the inherited renderer (or to `ExtensionFallbackNode`).
 *
 * @example
 *   provideExtensions({ "chatom.link-card": LinkCardRenderer })
 */
export function provideExtensions(overrides: ExtensionRegistry): void {
  const parent = inject(extensionsKey, EMPTY);
  provide(extensionsKey, Object.freeze({ ...parent, ...overrides }));
}

/**
 * Read the merged extension-renderer registry for the current subtree. Returns an
 * empty (frozen) map when no `provideExtensions`/`<ChatomContent>` is in scope.
 */
export function useExtensions(): Readonly<ExtensionRegistry> {
  return inject(extensionsKey, EMPTY);
}

/**
 * Provide the current message's resolved `nodes[]` to the subtree. Called by
 * `<ChatomContent>` so renderers can resolve their own state by `instanceId`.
 * Internal seam — consumers use the `nodes` prop on `<ChatomContent>`.
 */
export function provideExtensionState(
  nodes: ComputedRef<readonly MessageExtension[]>,
): void {
  provide(extensionStateKey, nodes);
}

/**
 * Resolve one extension instance's state by `instanceId`. Returns the resolved
 * `data` from the message's `nodes[]` companion when an entry matches;
 * otherwise `undefined` so the caller falls back to the node's `attrs.data`
 * snapshot. Reactive — re-resolves when the provided `nodes[]` changes.
 *
 * Render-only nodes have no child-row state, so no entry exists and the
 * caller renders from the node snapshot. Stateful nodes resolve to the
 * child-row state merged onto the snapshot (resolved OVERRIDES snapshot).
 */
export function useExtensionState(
  instanceId: MaybeRefOrGetter<string>,
): ComputedRef<Record<string, unknown> | undefined> {
  const state = inject(extensionStateKey, undefined);
  return computed(() => {
    const id = toValue(instanceId);
    const list = state?.value ?? EMPTY_STATE;
    const match = list.find((entry) => entry.instanceId === id);
    return match?.data;
  });
}

/**
 * Resolve an extension instance's effective render data: the resolved
 * `nodes[]` state when present, else the node's `attrs.data` snapshot. This
 * is the data the walker hands a renderer; resolved state OVERRIDES the snapshot.
 *
 * Pure helper (no inject) so the walker can call it per node with the snapshot it
 * already holds, and tests can exercise the precedence directly.
 */
export function resolveExtensionData(
  instanceId: string | undefined,
  snapshot: Record<string, unknown> | undefined,
  nodes: readonly MessageExtension[] | null | undefined,
): Record<string, unknown> {
  const snap = snapshot ?? {};
  if (instanceId === undefined || nodes == null) {
    return snap;
  }
  const match = nodes.find((entry) => entry.instanceId === instanceId);
  if (!match) {
    return snap;
  }
  // Resolved state overrides the snapshot, key by key.
  return { ...snap, ...match.data };
}

/**
 * Provide the current message's `(channelId, messageId)` to the subtree,
 * so an extension renderer (or `useExtensionAction`) can obtain its action target
 * without the host wiring it manually. Called by `<ChatomContent>` from its
 * `channelId`/`messageId` props. Internal seam — consumers pass the props.
 */
export function provideMessageContext(
  context: ComputedRef<MessageContext>,
): void {
  provide(messageContextKey, context);
}

/**
 * Read the current message context `(channelId, messageId)` for the subtree.
 * Returns a stable EMPTY context (`""`/`""`) when no `<ChatomContent>` is in scope
 * or the host did not pass ids — a stateful renderer then has no action target.
 * Reactive — re-resolves when the host swaps the ids.
 *
 * @example
 *   const ctx = injectMessageContext();
 *   const { act } = useExtensionAction(
 *     () => ctx.value.channelId,
 *     () => ctx.value.messageId,
 *     instanceId,
 *   );
 */
export function injectMessageContext(): ComputedRef<MessageContext> {
  const injected = inject(messageContextKey, undefined);
  return injected ?? computed(() => EMPTY_CONTEXT);
}

export { extensionsKey, extensionStateKey, messageContextKey };
