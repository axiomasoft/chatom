/**
 * Node renderer registry (Slice 2, plan §0.3 + §B).
 *
 * The chatom message body is a canonical JSON document (`MessageDocument`). Each
 * engine renders it by walking the tree and dispatching `node.type → component`.
 * This registry IS that dispatch table: a `Record<nodeType, Component>` carried
 * down the tree via provide/inject, with a frozen shallow-merge on nest — the
 * EXACT same mechanics as the component-override registry in
 * `../components/registry.ts`, deliberately mirrored so the two seams behave
 * identically.
 *
 * It is a SEPARATE, OPEN key-space from the (closed) component-override registry:
 *  - `useComponents` reskins a fixed set of base COMPONENTS (Avatar, the row, …);
 *  - this registry maps an open set of node TYPES (`text`, `mention`, `link`, …,
 *    and later extension slugs like `chatom.poll`) to a renderer.
 *
 * A `unknownNode` entry is GUARANTEED to exist (the base defaults install one),
 * so an unknown/newer/older node type always has a renderer — it never blanks or
 * throws. Resolution is deterministic: `nodes[node.type] ?? nodes.unknownNode`.
 */

import {
  inject,
  provide,
  type Component,
  type InjectionKey,
} from "vue";

/**
 * The node-type → component map. Keys are document node types (`text`,
 * `paragraph`, `mention`, `link`, `emoji`, `extension`) plus the mandatory
 * `unknownNode` fallback; later, extension slugs (`chatom.poll`) join the same
 * map. The key-space is intentionally OPEN — any string node type may be
 * registered — unlike the closed `ComponentOverrides`.
 */
export interface NodeRegistry {
  /** Guaranteed fallback for any node type without a dedicated renderer. */
  unknownNode?: Component;
  [nodeType: string]: Component | undefined;
}

/** Injection key carrying the merged node-renderer map down the tree. */
const nodesKey: InjectionKey<Readonly<NodeRegistry>> = Symbol("chatom:nodes");

/** The empty default registry — frozen and shared so `inject` is allocation-free. */
const EMPTY: Readonly<NodeRegistry> = Object.freeze({});

/**
 * Provide node renderers to the current subtree. Shallow-merges over any registry
 * provided by an ancestor (and over the base defaults installed by
 * `<ChatomContent>`), so nested providers compose: inner keys win, outer keys are
 * inherited. Call inside a component's `setup()`. Pass only the node types you
 * want to register/replace; everything else falls back to the inherited renderer.
 */
export function provideNodes(overrides: NodeRegistry): void {
  const parent = inject(nodesKey, EMPTY);
  provide(nodesKey, Object.freeze({ ...parent, ...overrides }));
}

/**
 * Read the merged node-renderer registry for the current subtree. Returns an
 * empty (frozen) map when no `provideNodes`/`<ChatomContent>` is in scope.
 */
export function useNodes(): Readonly<NodeRegistry> {
  return inject(nodesKey, EMPTY);
}

/**
 * Resolve one node type to its renderer, deterministically falling through to
 * the registry's `unknownNode`, then to the supplied `fallback`. The walker calls
 * this for every node: a type with no registered component renders via
 * `unknownNode`, never blank.
 */
export function resolveNode(
  registry: Readonly<NodeRegistry>,
  nodeType: string,
  fallback: Component,
): Component {
  return registry[nodeType] ?? registry.unknownNode ?? fallback;
}

export { nodesKey };
