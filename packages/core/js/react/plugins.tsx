import { createContext, useContext, useMemo, type ComponentType, type ReactNode } from "react";
import { RendererRegistry, type ChatomPlugin } from "@axiomasoft/chatom";
import type { NodeProps } from "./content/nodes.js";

export { RendererRegistry, ChatomRegistryError } from "@axiomasoft/chatom";
export { ChatomProvider, type ChatomProviderProps } from "./context.js";

export type NodeRenderer = ComponentType<NodeProps>;
export type ReactChatomPlugin = ChatomPlugin<NodeRenderer>;

const EMPTY = Object.freeze({});
const RenderersContext = createContext<Readonly<Record<string, NodeRenderer>>>(EMPTY);

/** Internal provider shared with ChatomProvider; nested registries stay isolated. */
export function NodeRenderersProvider({ plugins, children }: {
  plugins?: readonly ReactChatomPlugin[] | undefined;
  children?: ReactNode;
}): ReactNode {
  const parent = useContext(RenderersContext);
  const renderers = useMemo(() => {
    const registry = new RendererRegistry<NodeRenderer>(parent);
    for (const plugin of plugins ?? []) {
      for (const [slug, renderer] of Object.entries(plugin.renderers ?? {})) {
        registry.register(slug, renderer);
      }
    }
    return registry.freeze();
  }, [parent, plugins]);
  return <RenderersContext.Provider value={renderers}>{children}</RenderersContext.Provider>;
}

export function useNodeRenderers(): Readonly<Record<string, NodeRenderer>> {
  return useContext(RenderersContext);
}
