# pplx-10-renderer-registry

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** Vue 3 and React plugin renderer registry pattern for rich content nodes: app.use plugin with provide/inject, React context, duplicate registration error, fallback for unknown node, examples from Tiptap NodeView, BlockNote custom blocks
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

Use a per-application renderer registry: map each rich-content node type to its Vue or React component, resolve by node type at render time, and render a visible fallback when no renderer exists. In Vue, install the registry with app.use() and expose it through app-level provide; in React, put the registry in Context.

Shared contract: RendererRegistry<T> with Map; register(type, renderer) throws `Renderer already registered for node type "${type}"` on duplicate. A deliberate duplicate error is usually better than "last registration wins": it catches plugin collisions early and makes resolution independent of import or plugin-install order. If overrides are supported, make them explicit with a separate replace() or override: true API.

Vue 3: createContentPlugin(configure) → { install(app) { app.provide(rendererKey, registry) } }; useRendererRegistry() throws if not installed; RichNode renders Renderer or `<div class="unknown-node" data-node-type=...>Unsupported content: ${type}</div>`. Create a separate registry per app rather than a module-level mutable singleton (tests, SSR).

React: RendererRegistryContext = createContext<ReactRendererRegistry | null>(null); ContentRendererProvider; RichNode uses useContext; do not mutate the registry through Context after mount without a subscription mechanism.

Tiptap: addNodeView() returns ReactNodeViewRenderer(Component); BlockNote: createReactBlockSpec() defines type, props, content model, render. Editor schema is the authoritative list; a separate renderer registry is most useful for generic read-only viewers where some stored node types may not have an editor extension loaded.

Fallback policy: preserve the unknown type and raw node data in diagnostics; don't silently drop. For editing, decide separately whether unknown nodes are read-only, editable placeholders, or rejected. Treat duplicate registrations as startup/configuration errors. Keep persisted node data independent of component names.

Sources: 1. https://tiptap.dev/docs/editor/extensions/custom-extensions/node-views/react 2. https://www.blocknotejs.org/docs/features/custom-schemas/custom-blocks
