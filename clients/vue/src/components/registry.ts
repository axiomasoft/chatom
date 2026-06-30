/**
 * Typed component-override registry (U4b, plan §4.1).
 *
 * The override registry is the headless seam that lets a consumer GLOBALLY swap
 * a base component (Avatar, the message row, the composer, …) for their own,
 * without threading a named slot through every call site. A base component asks
 * the registry for its override and falls back to its own default — so a single
 * `provideComponents({ Avatar: MyAvatar })` near the root re-skins every avatar
 * in the subtree.
 *
 * This is deliberately a SEPARATE mechanism from slots and props:
 *  - slots override ONE instance at the call site (`#message` on a list);
 *  - the registry overrides a COMPONENT everywhere below the provider;
 *  - props pass DATA, the registry never does (an override reads its data from
 *    the same props the default does — a stable contract, plan §4.1).
 *
 * Registries nest: a nested `provideComponents` shallow-merges over the parent's,
 * so a thread panel can swap just its composer while inheriting the rest.
 *
 * Type-safety: {@link ComponentOverrides} keys are a closed, documented set; each
 * value is a Vue {@link Component}. We keep the value type as `Component` (not a
 * fully-parameterized props contract) on purpose — Vue's runtime `<component :is>`
 * resolution does not type-check slot/prop wiring across an indirection anyway,
 * and over-constraining here would reject perfectly good consumer components. The
 * VALUE that the registry guarantees is the documented KEY set.
 */

import {
  inject,
  provide,
  type Component,
  type InjectionKey,
} from "vue";

/**
 * The closed set of override-able base components (plan §4.1). Adding a key here
 * is the documented way to widen the override surface — there is no "find it in
 * the code" guesswork (the GetStream anti-pattern the plan calls out).
 */
export interface ComponentOverrides {
  /** Avatar (id/url/name → image or initials). */
  Avatar?: Component;
  /** A single message row. */
  Message?: Component;
  /** The hover/context action menu on a message. */
  MessageActions?: Component;
  /** The reaction summary strip under a message. */
  MessageReactions?: Component;
  /** The emoji picker opened by the "react" action. */
  ReactionPicker?: Component;
  /** The attachment renderer (images + file chips). */
  MessageAttachments?: Component;
  /** The message body renderer (mention highlighting). */
  MessageBody?: Component;
  /** The composer / message input. */
  MessageInput?: Component;
  /** A single channel-list row. */
  ChannelPreview?: Component;
  /** The typing indicator. */
  TypingIndicator?: Component;
}

/** A registry key (one of the {@link ComponentOverrides} keys). */
export type ComponentKey = keyof ComponentOverrides;

/** Injection key carrying the merged override map down the tree. */
const componentsKey: InjectionKey<Readonly<ComponentOverrides>> =
  Symbol("chatom:components");

/**
 * Provide a map of component overrides to the current subtree. Shallow-merges
 * over any registry provided by an ancestor, so nested providers compose:
 * inner keys win, outer keys are inherited.
 *
 * Call inside a component's `setup()` (it uses Vue `provide`). Pass only the keys
 * you want to replace; everything else falls back to the base default.
 */
export function provideComponents(overrides: ComponentOverrides): void {
  const parent = inject(componentsKey, EMPTY);
  provide(componentsKey, Object.freeze({ ...parent, ...overrides }));
}

/**
 * Read the merged override registry for the current subtree. Returns an empty
 * (frozen) map when no `provideComponents`/`ChatomComponents` is in scope.
 */
export function useComponents(): Readonly<ComponentOverrides> {
  return inject(componentsKey, EMPTY);
}

/**
 * Resolve one registry key to either its consumer override or the supplied
 * `fallback` default. Base components call this to render
 * `<component :is="resolveComponent('Avatar', DefaultAvatar)" …>`.
 */
export function resolveComponent(
  registry: Readonly<ComponentOverrides>,
  key: ComponentKey,
  fallback: Component,
): Component {
  return registry[key] ?? fallback;
}

/** The empty default registry — frozen and shared so `inject` is allocation-free. */
const EMPTY: Readonly<ComponentOverrides> = Object.freeze({});

export { componentsKey };
