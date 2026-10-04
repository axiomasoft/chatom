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
 * so a thread pane can swap just its composer while inheriting the rest.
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
  markRaw,
  provide,
  shallowReactive,
  toRaw,
  toValue,
  watchEffect,
  type Component,
  type InjectionKey,
  type MaybeRefOrGetter,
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
 * Reactive variant of {@link provideComponents}: accepts a ref/getter and keeps
 * the provided registry in sync as the source changes, so a consumer can TOGGLE
 * an override at runtime (e.g. a "use my avatar" switch) and have it re-skin the
 * subtree live. Static callers should prefer {@link provideComponents}; this one
 * backs `<ChatomComponents>`, whose `overrides` prop may be reactive.
 *
 * It provides a single `shallowReactive` object (stable identity) repopulated by
 * a `watchEffect`, so descendants that read `registry[key]` inside their own
 * `computed` re-track on every change. `shallow` keeps the Component VALUES raw
 * (Vue must not deep-proxy a component); only the key set is reactive. Keys
 * removed from the source are deleted, so flipping an override OFF restores the
 * base default.
 */
export function provideReactiveComponents(
  source: MaybeRefOrGetter<ComponentOverrides>,
): void {
  const parent = inject(componentsKey, EMPTY);
  const registry = shallowReactive<ComponentOverrides>({ ...parent });

  watchEffect(() => {
    const overrides = toValue(source);
    const merged: ComponentOverrides = { ...parent, ...overrides };
    // Sync in place to keep the provided object's identity stable.
    for (const key of Object.keys(registry) as ComponentKey[]) {
      if (!(key in merged)) {
        Reflect.deleteProperty(registry, key);
      }
    }
    for (const key of Object.keys(merged) as ComponentKey[]) {
      const component = merged[key];
      if (component === undefined) {
        Reflect.deleteProperty(registry, key);
        continue;
      }
      // Store the RAW, `markRaw`-tagged component: the source map may itself be a
      // reactive prop, so unwrap (`toRaw`) before tagging — Vue must never
      // deep-proxy a Component value (it warns + adds overhead). Only the
      // registry's key set needs to be reactive.
      registry[key] = markRaw(toRaw(component));
    }
  });

  provide(componentsKey, registry as Readonly<ComponentOverrides>);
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
