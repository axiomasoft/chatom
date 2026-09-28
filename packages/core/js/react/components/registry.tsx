/**
 * Typed component-override registry (U4b, plan §4.1) — the React analog of
 * `@axiomasoft/chatom/vue`'s `provideComponents` / `<ChatomComponents>`.
 *
 * The override registry is the headless seam that lets a consumer GLOBALLY swap
 * a base component (Avatar, the message row, the composer, …) for their own,
 * without threading a render-prop through every call site. A base component asks
 * the registry for its override and falls back to its own default — so a single
 * `<ChatomComponents overrides={{ Avatar: MyAvatar }}>` near the root re-skins
 * every avatar in the subtree.
 *
 * This is deliberately a SEPARATE mechanism from props/children:
 *  - children override ONE instance at the call site;
 *  - the registry overrides a COMPONENT everywhere below the provider;
 *  - props pass DATA, the registry never does (an override reads its data from
 *    the same props the default does — a stable contract, plan §4.1).
 *
 * Registries nest: a nested `<ChatomComponents>` shallow-merges over the
 * parent's, so a thread panel can swap just its composer while inheriting the
 * rest.
 *
 * Type-safety: {@link ComponentOverrides} keys are a closed, documented set; each
 * value is a React {@link ComponentType}. We keep the value type loose
 * (`ComponentType<any>`) on purpose — a `<DynamicComponent>` indirection cannot
 * type-check prop wiring across the seam anyway, and over-constraining here would
 * reject perfectly good consumer components. The VALUE the registry guarantees is
 * the documented KEY set.
 */

import {
  createContext,
  useContext,
  useMemo,
  type ComponentType,
  type ReactNode,
} from "react";

/* eslint-disable @typescript-eslint/no-explicit-any */
/** Any React component — the registry does not constrain prop shape (see header). */
type AnyComponent = ComponentType<any>;
/* eslint-enable @typescript-eslint/no-explicit-any */

/**
 * The closed set of override-able base components (plan §4.1). Adding a key here
 * is the documented way to widen the override surface — there is no "find it in
 * the code" guesswork (the GetStream anti-pattern the plan calls out).
 */
export interface ComponentOverrides {
  /** Avatar (id/url/name → image or initials). */
  Avatar?: AnyComponent;
  /** A single message row. */
  Message?: AnyComponent;
  /** The message body renderer (mention highlighting). */
  MessageBody?: AnyComponent;
  /** The composer / message input. */
  MessageInput?: AnyComponent;
  /** A single channel-list row. */
  ChannelPreview?: AnyComponent;
  /** The typing indicator. */
  TypingIndicator?: AnyComponent;
}

/** A registry key (one of the {@link ComponentOverrides} keys). */
export type ComponentKey = keyof ComponentOverrides;

/** The empty default registry — frozen and shared so the context default is allocation-free. */
const EMPTY: Readonly<ComponentOverrides> = Object.freeze({});

/** Context carrying the merged override map down the tree. */
const ComponentsContext =
  createContext<Readonly<ComponentOverrides>>(EMPTY);
ComponentsContext.displayName = "ChatomComponentsContext";

/** Props for {@link ChatomComponents}. */
export interface ChatomComponentsProps {
  /** The component overrides to provide to the subtree. */
  overrides: ComponentOverrides;
  /** The subtree that should see the overrides. */
  children?: ReactNode;
}

/**
 * Provide a map of component overrides to a subtree (the React analog of Vue's
 * `<ChatomComponents>`). Shallow-merges over any registry provided by an
 * ancestor, so nested providers compose: inner keys win, outer keys inherited.
 * Pass only the keys you want to replace; everything else falls back to the base
 * default. Renders only its children — it owns no markup.
 *
 *   <ChatomComponents overrides={{ Avatar: MyAvatar }}>
 *     <ChannelView channelId={id} />   // sees MyAvatar
 *   </ChatomComponents>
 */
export function ChatomComponents({
  overrides,
  children,
}: ChatomComponentsProps): ReactNode {
  const parent = useContext(ComponentsContext);
  // Shallow-merge over the ancestor registry; stable identity per dependency set
  // so descendants only re-render when the effective map changes.
  const merged = useMemo<Readonly<ComponentOverrides>>(
    () => Object.freeze({ ...parent, ...overrides }),
    [parent, overrides],
  );
  return (
    <ComponentsContext.Provider value={merged}>
      {children}
    </ComponentsContext.Provider>
  );
}

/**
 * Read the merged override registry for the current subtree. Returns an empty
 * (frozen) map when no `<ChatomComponents>` is in scope.
 */
export function useComponents(): Readonly<ComponentOverrides> {
  return useContext(ComponentsContext);
}

/**
 * Resolve one registry key to either its consumer override or the supplied
 * `fallback` default. Base components call this to pick the component to render:
 * `const A = resolveComponent(registry, "Avatar", DefaultAvatar)`.
 */
export function resolveComponent<P>(
  registry: Readonly<ComponentOverrides>,
  key: ComponentKey,
  fallback: ComponentType<P>,
): ComponentType<P> {
  return (registry[key] as ComponentType<P> | undefined) ?? fallback;
}
