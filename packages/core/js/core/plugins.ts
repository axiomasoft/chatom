/** Framework-free declarations shared by the Vue and React plugin adapters. */
export interface ChatomNodeDefinition {
  slug: string;
  version: number;
  upgrade?: (data: unknown, from: number) => unknown;
}

export interface ChatomPlugin<C = unknown> {
  id: string;
  nodes?: readonly ChatomNodeDefinition[];
  renderers?: Readonly<Record<string, C>>;
}

export class ChatomRegistryError extends Error {
  override name = "ChatomRegistryError";
}

/** Each app/subtree owns its registry; snapshots cannot mutate registrations. */
export class RendererRegistry<C> {
  private readonly renderers = new Map<string, C>();

  constructor(initial: Readonly<Record<string, C | undefined>> = {}) {
    for (const [slug, renderer] of Object.entries(initial)) {
      if (renderer !== undefined) this.renderers.set(slug, renderer);
    }
  }

  register(slug: string, renderer: C, options: { replace?: boolean } = {}): void {
    if (this.renderers.has(slug) && !options.replace) {
      throw new ChatomRegistryError(`Renderer already registered for "${slug}"`);
    }
    this.renderers.set(slug, renderer);
  }

  freeze(): Readonly<Record<string, C>> {
    return Object.freeze(Object.fromEntries(this.renderers));
  }
}
